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
 *      spare dots) and still opens by itself at 6 — run in node against the
 *      page's own script (text checks when node is missing);
 *    - the four recovery items sit inside ONE collapsed <details class="lk-more">
 *      with an inline key SVG; every href, form, mode, next= and CSRF field is
 *      the same as on the page at MC1_BASE (default 6f802beb = the live release
 *      before mc1), the "Password or another account" URL unchanged;
 *    - the help links after it stay hidden on the lock screen; the classic,
 *      gold and pixel looks style the new button (gold: colours only).
 *
 *  3 Dec 2026 (mc2, owner's design canvas Main.dc.html "Login, PIN lock"):
 *    - navy page (#0C306C, no orange), brand row (white logo tile, wordmark,
 *      red bar), 64px clock + Nepali date, a name pill with the staff / agent
 *      code (never a mobile number), 16px white dots 22px apart, a bilingual
 *      hint under them (aria-live), 76px ringed keys with 30px digits that step
 *      down on shorter phones, a royal OK key that is ALWAYS shown (a known
 *      length still opens by itself; OK before that does nothing), a delete key
 *      icon, aria-labels, a 44px help line;
 *    - "other ways" is a bottom sheet built on the same <details>: a scrim
 *      (summary::after, so a tap on it closes the sheet even without JS), a
 *      title, rows with stroke icons and a Nepali line + English line, a red
 *      "remove from this phone" row and a Close button that JS shows; Esc,
 *      the scrim and Close shut it (sheet script run in node).
 *  mc2 review fixes:
 *    - phone steps one at a time (58px keys, then clock, then tile, then red
 *      bar, then date, then 54px keys), so the keypad stays big while there is
 *      room; the same steps 44px lower when the APK line is gone (in the app);
 *    - admin dark / AMOLED mode keeps the classic lock navy (#0C306C, like its
 *      browser bar); gold and pixel untouched;
 *    - the always-shown OK key is the remembered-phone lock's only: the code
 *      door's PIN forms hide it for a known length again; OK too early on the
 *      lock nudges the dots and the hint says what is missing (data-s).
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
/** The page's inline script that holds every one of $needles ('' when none does). */
function scriptWith(string $page, array $needles): string {
    preg_match_all('~<script>(.*?)</script>~s', $page, $m);
    foreach ($m[1] as $js) {
        $all = true;
        foreach ($needles as $n) {
            $all = $all && str_contains($js, $n);
        }
        if ($all) {
            return $js;
        }
    }
    return '';
}
/** The keypad script (the one that wires every PIN form). */
function keypadJs(string $page): string {
    return scriptWith($page, ['form[data-qk-form="pin"]', 'function draw()']);
}
/** The main (classic) <style> block: the first one in <head>. */
function mainCss(string $page): string {
    return preg_match('~<style>(.*?)</style>~s', $page, $m) === 1 ? $m[1] : '';
}
/** The structure the sheet must keep from the base: every href, <form> tag and hidden input, in order. */
function itemShape(string $list): array {
    preg_match_all('~href="([^"]*)"~', $list, $h);
    preg_match_all('~<form\b[^>]*>~', $list, $f);
    preg_match_all('~<input type="hidden"[^>]*>~', $list, $i);
    return ['href' => $h[1], 'form' => $f[0], 'hidden' => $i[0]];
}
/** The value of <meta name="theme-color">. */
function themeColor(string $page): string {
    return preg_match('~<meta name="theme-color" content="([^"]*)">~', $page, $m) === 1 ? $m[1] : '';
}
/** A <p class="lk-hint" ...> attribute ('' when there is no hint). */
function hintAttr(string $page, string $attr): string {
    if (preg_match('~<p class="lk-hint"[^>]*>~', $page, $m) !== 1) {
        return '';
    }
    return preg_match('~\b' . preg_quote($attr, '~') . '="([^"]*)"~', $m[0], $a) === 1 ? html_entity_decode($a[1], ENT_QUOTES, 'UTF-8') : '';
}
/** Run a JS file in node; returns the decoded JSON it prints, or the raw output on failure. */
function nodeJson(string $code, string $tag): array|string {
    $tmp = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'mc1-' . $tag . '-' . getmypid() . '.js';
    file_put_contents($tmp, $code);
    $raw = (string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    $r = json_decode(trim($raw), true);
    return is_array($r) ? $r : $raw;
}

echo "\n=== mc1 + mc2: remembered-phone lock screen (canvas look, PIN dots, other-ways sheet) ===\n\n";

if (!QuickUnlock::ready()) {
    echo "  SKIP  quick unlock columns missing (run the quick-unlock migration first)\n";
    exit(0);
}
require_once INCLUDE_PATH . '/codelogin.php';

/* ---- throwaway accounts ---------------------------------------------------- */
const MC1_PW = 'mc1-Lock-pw-73q';
$users = [
    'zzmc1-lock4'   => '9000077401',   // 4-digit PIN + security question (all four recovery items)
    'zzmc1-lock6'   => '9000077402',   // 6-digit PIN + pattern (the PIN form starts hidden)
    'zzmc1-lockold' => '9000077403',   // PIN of unknown length (pin_len NULL, an older PIN)
    'zzmc1-lockpw'  => '9000077404',   // no PIN / pattern: WhatsApp / password on the lock screen
    '9000077405'    => '9000077405',   // a username that is a mobile number: the pill must not show it as a code
];
$ids = [];
$cleanup = static function () use ($users): void {
    foreach (array_keys($users) as $u) {
        $id = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => (string) $u], 0);
        if ($id > 0) {
            Database::run("DELETE FROM audit_logs WHERE entity_type = 'admin' AND entity_id = :i AND action LIKE 'admin.unlock.%'", ['i' => (string) $id]);
            Database::run('DELETE FROM admins WHERE id = :i', ['i' => $id]);
        }
    }
};
$cleanup();
register_shutdown_function($cleanup);

foreach ($users as $u => $phone) {
    $u = (string) $u;
    $clash = (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE (phone = :p OR username = :p2) AND username <> :u', ['p' => $phone, 'p2' => $phone, 'u' => $u], 0);
    if ($clash > 0) {
        check("test mobile $phone is free on this database", false, 'another account uses it');
        exit(1);
    }
    $ids[$u] = (int) Database::insert('admins', [
        'username' => $u, 'password_hash' => Security::hashPassword(MC1_PW), 'full_name' => 'ZZTEST mc1 ' . ($u === '9000077405' ? 'lockmob' : $u),
        'phone' => $phone, 'role' => 'agent', 'is_active' => 1, 'must_change_pw' => 0,
    ]);
}
QuickUnlock::set($ids['zzmc1-lock4'], 'pin', '4826');
QuickUnlock::set($ids['zzmc1-lock6'], 'pin', '482619');
QuickUnlock::set($ids['zzmc1-lock6'], 'pattern', '0-1-2-5');
QuickUnlock::set($ids['zzmc1-lockold'], 'pin', '4826');
QuickUnlock::set($ids['9000077405'], 'pin', '4826');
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

/* ---- 1b. mc2: the canvas look in the markup ------------------------------------ */
section('canvas look: brand row, clock, name pill, hint, keys, help line (mc2)');
check('the lock is the full-screen phone column (main.box.lk-main)', str_contains($page, '<main class="box lk-main" data-door="one">'));
check('brand row: logo in a tile, wordmark "S HARI GLOBAL", red bar',
    preg_match('~<div class="logo lk-brand"><img [^>]*width="42" height="31"><b class="lk-wm">S HARI GLOBAL</b></div><i class="lk-bar" aria-hidden="true"></i>~', $page) === 1);
check('browser bar colour is the lock navy (#0C306C)', themeColor($page) === '#0C306C', themeColor($page));
check('clock and date boxes are there (the date is filled in Nepali by the script)', str_contains($page, '<div class="lk-clock" id="lkClock" aria-hidden="true">--:--</div><div class="lk-date" id="lkDate"></div>'));
$cd4 = trim(CodeLogin::codeFor($ids['zzmc1-lock4']));
$pill = preg_match('~<div class="who lk-who">(.*?)</div>~s', $page, $pm) === 1 ? $pm[1] : '';
check('name pill: lock icon (stroke SVG), the name, then the staff / agent code',
    str_contains($pill, '<svg') && str_contains($pill, 'stroke="currentColor"') && str_contains($pill, '<span class="lk-nm">ZZTEST mc1 zzmc1-lock4</span>')
    && $cd4 !== '' && str_contains($pill, '<span class="lk-cd">' . htmlspecialchars($cd4, ENT_QUOTES) . '</span>'), "code=$cd4");
check('the old bare name line is gone from the lock (one pill)', substr_count($page, 'class="who') === 1);
check('hint under the dots: hidden until the keypad starts, read out (aria-live), 4-digit text, "checking" text',
    str_contains($page, '<p class="lk-hint" hidden aria-live="polite"')
    && hintAttr($page, 'data-t') === '४ अङ्कको PIN हाल्नुहोस् · Enter 4-digit PIN'
    && hintAttr($page, 'data-c') === 'PIN पूरा — जाँच हुँदैछ… · Checking…', hintAttr($page, 'data-t'));
check('hint for OK pressed too early (data-s): bilingual, says 4 digits', hintAttr($page, 'data-s') === 'पहिले ४ अङ्क पूरा गर्नुहोस् · Enter all 4 digits first', hintAttr($page, 'data-s'));
check('the hint sits right after the dots, before the keys', preg_match('~<div class="lk-dots" hidden aria-hidden="true"></div>\s*(<\?php.*?\?>)?\s*<p class="lk-hint"[^>]*></p>\s*<div class="lk-keys" hidden>~s', $page) === 1);
$keys = preg_match('~<div class="lk-keys" hidden>(.*?)</div>~s', $page, $km) === 1 ? $km[1] : '';
check('keys: 1-9, 0, a delete key (icon + aria-label) and an OK key (aria-label)',
    substr_count($keys, '<button type="button" data-k="') === 10
    && preg_match('~<button type="button" class="s" data-k="x" aria-label="मेटाउनुहोस् · Delete"><svg [^>]*aria-hidden="true"[^>]*>.*?</svg></button>~s', $keys) === 1
    && str_contains($keys, '<button type="button" class="go" data-k="ok" aria-label="खोल्नुहोस् · Unlock">OK</button>'));
check('no emoji / text arrow on the delete key any more', !str_contains($keys, '⌫') && !str_contains($keys, '←'));
if (str_contains($page, 'class="note lk-help"')) {
    check('help line: one tel:+ link with a phone icon, bilingual, the old 📞 line not printed on the lock',
        preg_match('~<p class="note lk-help"><a href="tel:\+\d{8,15}"><svg [^>]*>.*?</svg>मद्दत · Help: <span>[^<]+</span></a></p>~s', $page) === 1
        && !str_contains($page, '📞 मद्दत'));
} else {
    check('no help number on this database: no help line at all on the lock (never an empty tel:+ link)', !str_contains($page, '📞 मद्दत') && !str_contains($page, 'href="tel:+"'));
}

/* ---- 2. the recovery items: one collapsed <details class="lk-more"> (a bottom sheet) */
section('other ways: one button, opens a bottom sheet');
$more = lkMore($page);
$markup = (string) preg_replace('~<style[^>]*>.*?</style>~s', '', $page);
check('one <details class="lk-more"> on the page', $more !== null && substr_count($markup, '<details class="lk-more"') === 1);
check('it starts collapsed (no open attribute)', str_contains($page, '<details class="lk-more">') && !preg_match('/<details class="lk-more"[^>]*\bopen\b/', $page));
[$sum, $list] = $more ?? ['', ''];
check('summary reads "PIN बिर्सनुभयो? · Other ways"', trim(strip_tags($sum)) === 'PIN बिर्सनुभयो? · Other ways', trim(strip_tags($sum)));
check('summary icon is an inline stroke SVG (no emoji)', str_contains($sum, '<svg') && str_contains($sum, 'stroke="currentColor"') && str_contains($sum, 'aria-hidden="true"')
    && preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', strip_tags($sum)) === 0);
check('sheet title first: "अर्को तरिकाले खोल्नुहोस्" + "Other ways to open" (labels the dialog)',
    str_starts_with(ltrim($list), '<p class="lk-sh-t" id="lkShT">अर्को तरिकाले खोल्नुहोस् <small>Other ways to open</small></p>'));
check('Close button last, hidden until the script shows it (without JS the summary / scrim closes the sheet)',
    str_ends_with(rtrim($list), '<button type="button" class="lk-sh-x" data-lk-close hidden>बन्द गर्नुहोस् · Close</button>'));
$forgotForm = preg_match('~<form method="post" action="/admin/login\.php" class="lk-forgot">.*?</form>~s', $list, $fm) === 1 ? $fm[0] : '';
check('item 1: the WhatsApp "Forgot PIN" form (.lk-forgot) is inside', $forgotForm !== '');
check('item 1 keeps its CSRF field and next=quick-unlock.php',
    str_contains($forgotForm, 'name="' . CSRF_TOKEN_NAME . '" value="mc1-fixed-csrf-token"') && str_contains($forgotForm, '<input type="hidden" name="next" value="quick-unlock.php">')
    && preg_match('/name="mode" value="lock_(hi|code)"/', $forgotForm) === 1);
check('item 1 row: WhatsApp icon + Nepali line + English line (matching its mode)',
    preg_match('~<button type="submit"><svg class="lk-ic" [^>]*>.*?</svg><span>(WhatsApp बाट खोल्नुहोस् <small>Open with WhatsApp</small>|WhatsApp मा कोड पठाउनुहोस् <small>Get a code on WhatsApp</small>)</span></button>~s', $forgotForm, $f1) === 1
    && (str_contains($forgotForm, 'value="lock_hi"') === str_contains($f1[1] ?? '', 'Open with WhatsApp')));
if ($secOk) {
    check('item 2: the security-question link to /admin/recover.php is inside, icon + two lines',
        preg_match('~<a href="/admin/recover\.php"><svg class="lk-ic" [^>]*>.*?</svg><span>सुरक्षा प्रश्नले नयाँ PIN <small>New PIN by security question</small></span></a>~s', $list) === 1);
} else {
    skip('security question columns missing: item 2 (recover.php) not drawn');
}
$otherUrl = '/admin/login.php?step=start&amp;classic=1&amp;other=1';
check('item 3: "Password or another account" inside, URL unchanged (' . $otherUrl . ')',
    preg_match('~<a href="' . preg_quote($otherUrl, '~') . '"><svg class="lk-ic" [^>]*>.*?</svg><span>पासवर्ड वा अर्को खाता <small>Password or another account</small></span></a>~s', $list) === 1);
check('item 4: "Not you? Remove from this phone" inside, same link, red row (class lk-forget, no inline style)',
    preg_match('~<a class="lk-forget" href="/admin/login\.php\?forget=1&amp;other=1"><svg [^>]*>.*?</svg><span>तपाईं होइन\? यो फोनबाट हटाउनुहोस् <small>Not you\? Remove from this phone</small></span></a>~s', $list) === 1
    && !str_contains($list, 'style='));
check('every row icon is a stroke SVG; no emoji anywhere in the sheet',
    substr_count($list, '<svg') === ($secOk ? 4 : 3) && substr_count($list, 'stroke="currentColor"') === substr_count($list, '<svg')
    && preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', strip_tags($list)) === 0);
$items = substr_count($list, '<form ') + substr_count($list, '<a ');
check('the list holds exactly the ' . ($secOk ? 4 : 3) . ' items', $items === ($secOk ? 4 : 3), "$items items");
check('none of them is also outside the box (each appears once on the page)',
    substr_count($page, 'class="lk-forgot"') === 1 && substr_count($page, 'forget=1&amp;other=1') === 1
    && substr_count($page, 'Password or another account') === 1 && substr_count($page, 'href="/admin/recover.php"') === ($secOk ? 1 : 0));
// the help links that follow stay hidden on the lock screen: they are a later sibling of the box
$after = (string) strstr($page, '</details>');
check('the help links block follows the box as a sibling (hidden by body.lock .lk-more~.links)',
    preg_match('~^</details>\s*<div class="links">~', $after) === 1);

/* ---- 3. the same links, forms and fields as before (the release before mc1) --- */
section('items unchanged against the base page (hrefs, forms, hidden fields)');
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
    $bs = itemShape($baseList);
    $ns = itemShape($list);
    check("every href is the base's, in the same order", $baseList !== '' && $bs['href'] === $ns['href'], implode(' | ', $ns['href']));
    check("every <form> tag is the base's (method, action, class)", $baseList !== '' && $bs['form'] === $ns['form'], implode(' | ', $ns['form']));
    check("every hidden field is the base's (CSRF, next=, mode)", $baseList !== '' && $bs['hidden'] !== [] && $bs['hidden'] === $ns['hidden'], implode(' ', $ns['hidden']));
    check("the same number of items as the base",
        substr_count($baseList, '<form ') + substr_count($baseList, '<a ') === $items);
    if (QuickUnlock::pinLenReady()) {
        check("base ($BASE) had no data-len on this form (the bug)", !str_contains(pinTag($basePage), 'data-len='));
    }
}

/* ---- 4. CSS -------------------------------------------------------------------- */
section('styles (main block)');
$css = mainCss($page);
check('main style block found', $css !== '' && !str_contains($css, ':root.lt-gold'));
check('summary: a 48px outline button, no browser marker',
    preg_match('/\.lk-more summary\{[^}]*display:flex[^}]*min-height:48px[^}]*border:1\.5px solid[^}]*list-style:none/', $css) === 1
    && str_contains($css, '.lk-more summary::-webkit-details-marker{display:none}'));
check('lock: the help links after the box stay hidden (as .links~.links did)', str_contains($css, 'body.lock .lk-more~.links{display:none}') && str_contains($css, 'body.lock .links~.links{display:none}'));
check('lock summary: thin light ring on navy, white text, 15px',
    str_contains($css, 'body.lock .lk-more summary{padding:0 20px;border-width:1px;border-color:rgba(185,201,230,.45);border-radius:14px;background:transparent;color:#fff;font-size:15px}'));
check('sheet: fixed to the bottom over a scrim, rounded top, card colours (follows the theme)',
    preg_match('/body\.lock \.lk-more \.links\{position:fixed;left:0;right:0;bottom:0;z-index:61;[^}]*max-width:480px;[^}]*border-radius:22px 22px 0 0;background:var\(--card\);color:var\(--ink\)/', $css) === 1);
check('scrim: the open summary\'s ::after covers the page under the sheet (a tap on it closes, no JS needed)',
    str_contains($css, 'body.lock .lk-more[open]>summary::after{content:"";position:fixed;inset:0;z-index:60;background:rgba(11,18,32,.55)'));
check('sheet rows: 56px, left-aligned, ringed; second line 14px',
    preg_match('/body\.lock \.lk-more \.links a,body\.lock \.lk-more \.links \.lk-forgot button\{display:flex;[^}]*justify-content:flex-start;[^}]*width:100%;min-height:56px;[^}]*border:1px solid var\(--line\)/', $css) === 1
    && str_contains($css, 'body.lock .lk-more .links small{font-size:14px;'));
check('red "remove from this phone" row (#B42525 on white; #FF8A8A in dark mode); the old pink !important rule is gone',
    str_contains($css, 'body.lock .lk-more .links a.lk-forget{min-height:48px;border-color:transparent;color:#B42525}')
    && str_contains($css, ':root[data-theme="dark"] body.lock .lk-more .links a.lk-forget{color:#FF8A8A}')
    && !str_contains($css, 'a[href*="forget"]{color:#FF9AA5'));
check('Close button: 48px, ringed', preg_match('/body\.lock \.lk-more \.lk-sh-x\{display:flex;[^}]*min-height:48px;[^}]*border:1px solid #7D8AA0/', $css) === 1);
check('the page under an open sheet does not scroll; a desktop shows the sheet as a centred dialog',
    str_contains($css, 'html:has(.lk-more[open]){overflow:hidden}')
    && str_contains($css, '@media (min-width:900px) and (min-height:500px){body.lock .lk-more .links{top:0;bottom:0;height:fit-content;margin:auto;border-radius:22px}}'));
check('sheet motion only when the phone allows motion', str_contains($css, '@media (prefers-reduced-motion:no-preference){body.lock .lk-more[open] .links{animation:lkUp'));
check('navy page, white text', str_contains($css, 'body.lock{background:#0C306C;border-top:0;color:#fff}'));
$lockRules = [];   // selector => declarations of every rule that styles the lock (comments dropped)
preg_match_all('~(?:^|[{}\n])\s*([^{}@]*body(?:\.cu)?\.lock[^{}]*)\{([^{}]*)\}~', (string) preg_replace('~/\*.*?\*/~s', '', $css), $lr, PREG_SET_ORDER);
foreach ($lr as $r) {
    $lockRules[] = trim($r[1]) . '{' . $r[2] . '}';
}
$orange = array_values(array_filter($lockRules, static fn(string $r): bool => stripos($r, '#F07C1F') !== false));
check('no orange (#F07C1F) left in any lock rule', $lockRules !== [] && $orange === [], $orange[0] ?? (count($lockRules) . ' lock rules'));
check('brand row: white 48px logo tile, Cinzel wordmark, 64x3 red bar',
    preg_match('/body\.lock \.lk-brand img\{[^}]*width:48px;height:48px;[^}]*background:#fff;border-radius:12px/', $css) === 1
    && str_contains($css, 'body.lock .lk-wm{min-width:0;font:800 20px/24px Cinzel,')
    && str_contains($css, 'body.lock .lk-bar{display:block;width:64px;height:3px;margin:12px 0 0;border-radius:2px;background:#DC143C}'));
check('dots: 16px, 22px apart, #B9C9E6 ring, white when filled',
    str_contains($css, 'body.lock .lk-dots{gap:22px;') && str_contains($css, 'body.lock .lk-dots i{width:16px;height:16px;border-color:#B9C9E6}')
    && str_contains($css, 'body.lock .lk-dots i.on{background:#fff;border-color:#fff}'));
check('hint: 14px, light blue, centred', str_contains($css, 'body.lock .lk-hint{margin:10px 0 0;min-height:20px;font-size:14px;line-height:20px;font-weight:500;color:#B9C9E6;text-align:center}'));
check('keys: a thin ring, royal OK key (#0054A8), light focus ring',
    str_contains($css, 'body.lock .lk-keys button{border:1px solid rgba(185,201,230,.35)}')
    && str_contains($css, '.lk-keys button.go{background:#0054A8;font-size:18px;font-weight:700}')
    && str_contains($css, 'body.lock .lk-keys button:focus-visible{outline:3px solid #8FBFFF;outline-offset:2px}'));
check('phone: 64px clock, 76px keys with 30px digits, then 70 / 64 / 58 / 54 on shorter screens',
    str_contains($css, 'body.lock .lk-main .lk-clock{font-size:64px;line-height:68px;')
    && str_contains($css, 'body.lock .lk-main .lk-keys{grid-template-columns:repeat(3,76px);gap:16px 28px;')
    && str_contains($css, 'body.lock .lk-main .lk-keys button{width:76px;height:76px;font-size:30px}')
    && str_contains($css, 'body.lock .lk-main .lk-keys button{width:70px;height:70px;')
    && str_contains($css, 'body.lock .lk-main .lk-keys button{width:64px;height:64px;')
    && str_contains($css, 'body.lock .lk-main .lk-keys button{width:58px;height:58px;')
    && str_contains($css, 'body.lock .lk-main .lk-keys button{width:54px;height:54px;'));
check('phone: the other-ways button sits at the bottom of the column', str_contains($css, 'body.lock .lk-main .lk-more{margin:auto auto 0}'));
/* mc2 review: the phone steps, read back as [max-height => [selector => declarations]] for the lock column */
$steps = [];
$noApk = 'body.lock .lk-main:not(:has(> .apk-note))';
preg_match_all('~@media \(max-width:899px\) and \(max-height:(\d+)px\)\{(.*?)\n\}~s', $css, $sm, PREG_SET_ORDER);
foreach ($sm as $b) {
    preg_match_all('~^\s*([^{}\n]+)\{([^{}]*)\}~m', $b[2], $rr, PREG_SET_ORDER);
    foreach ($rr as $x) {
        $steps[(int) $b[1]][trim($x[1])] = $x[2];
    }
}
$stepOf = static function (string $sel, string $needle) use ($steps): ?int {   // the tallest max-height whose rule for $sel holds $needle
    $hit = null;
    foreach ($steps as $h => $rules) {
        if (str_contains($rules[$sel] ?? '', $needle) && ($hit === null || $h > $hit)) {
            $hit = $h;
        }
    }
    return $hit;
};
$M = 'body.lock .lk-main';
$k58 = $stepOf("$M .lk-keys button", 'width:58px');
$c36 = $stepOf("$M .lk-clock", 'font-size:36px');
$t36 = $stepOf("$M .lk-brand img", 'width:36px');
$barOff = $stepOf("$M .lk-bar", 'display:none');
$dateOff = $stepOf("$M .lk-date", 'display:none');
$k54 = $stepOf("$M .lk-keys button", 'width:54px');
check('phone steps: the 58px-key step alone keeps the 44px clock, the 48px tile and the red bar (clock, tile, bar go one by one, lower)',
    $k58 !== null && $c36 !== null && $t36 !== null && $barOff !== null && $k58 > $c36 && $c36 > $t36 && $t36 > $barOff, "keys58<=$k58 clock36<=$c36 tile36<=$t36 bar-off<=$barOff");
check('phone steps: the date goes after the red bar and the smallest keys come last; a 664px phone keeps the date',
    $dateOff !== null && $k54 !== null && $barOff > $dateOff && $dateOff > $k54 && $dateOff < 664, "date-off<=$dateOff keys54<=$k54");
$cut = array_filter(array_keys($steps[756] ?? []), static fn(string $sel): bool => str_starts_with($sel, 'body.lock .lk-main'));
check('phone steps: the 58px keys start under 760px and the old 4-in-1 cut at 756 is gone from the lock column',
    $k58 !== null && $k58 <= 760 && $cut === [], implode(' | ', $cut));
$pairs = 0;
foreach ($steps as $h => $rules) {
    foreach ($rules as $sel => $d) {
        if (str_starts_with($sel, "$M ") && !str_contains($sel, ',') && ($steps[$h - 44][str_replace($M, $noApk, $sel)] ?? null) === $d) {
            $pairs++;
        }
    }
}
$mRules = 0;
foreach ($steps as $rules) {
    foreach (array_keys($rules) as $sel) {
        $mRules += (int) (str_starts_with($sel, "$M ") && !str_contains($sel, ','));
    }
}
check('installed app (no APK line, .lk-main:not(:has(> .apk-note))): every phone step repeats 44px lower, same values', $mRules > 0 && $pairs === $mRules, "$pairs of $mRules");
check('installed app: the no-APK base sizes are spelled out (they outweigh the browser steps)',
    str_contains($css, "  $noApk .lk-keys button{width:76px;height:76px;font-size:30px}") && str_contains($css, "  $noApk .lk-clock{font-size:64px;line-height:68px;margin:28px 0 0}")
    && str_contains($css, "  $noApk .lk-bar{display:block;margin-top:12px}") && str_contains($css, "  $noApk .lk-date{display:block;line-height:26px;margin:0}"));
check('OK key digits stay 18px at every step (browser and app)', str_contains($css, "@media (max-width:899px){{$M} .lk-keys button.go,$noApk .lk-keys button.go{font-size:18px}}"));
check('the code door\'s own lock keeps its one short-phone step (smaller tile, no bar), not the remembered-phone column',
    str_contains($css, '  body.cu.lock .box:not(.lk-main) .lk-brand img{width:36px;height:36px;padding:6px 2px;border-radius:10px}')
    && str_contains($css, '  body.cu.lock .box:not(.lk-main) .lk-bar{display:none}') && !preg_match('/(^|[\s,])body\.cu\.lock \.lk-(brand|wm|bar)\b/m', $css));
check('admin dark / AMOLED mode: the classic lock stays navy (matches its #0C306C bar); gold and pixel left alone',
    str_contains($css, ':root[data-theme="dark"] body:where(.lock:not(.px)){background:#0C306C}')
    && strpos($css, ':root[data-theme="dark"] body:where(.lock:not(.px))') > strpos($css, ':root[data-theme="dark"] body{background:#0B1220}'));
check('early-OK nudge: own keyframes, none when the phone asks for less motion',
    str_contains($css, 'body.lock .lk-dots.lk-nudge{animation:lknudge .35s}') && str_contains($css, '@keyframes lknudge{')
    && str_contains($css, '@media (prefers-reduced-motion:reduce){body.lock .lk-dots.lk-nudge{animation:none}}'));
$small = [];
foreach ($lockRules as $r) {
    if (preg_match_all('/(?<![-\w])font-size:\s*([\d.]+)px/', $r, $fs) > 0) {
        foreach ($fs[1] as $px) {
            if ((float) $px < 14) {
                $small[] = $r;
            }
        }
    }
    if (preg_match_all('/(?<![-\w])font:[^;}]*?(?<![\d.])([\d.]+)px/i', $r, $fo) > 0) {   // the shorthand's size (font:800 20px/24px ...)
        foreach ($fo[1] as $px) {
            if ((float) $px < 14) {
                $small[] = $r;
            }
        }
    }
}
check('no text under 14px in any lock rule (owner rule)', $lockRules !== [] && $small === [], $small[0] ?? '');
check('Cinzel (the wordmark face) is loaded on the lock only, from our own server',
    preg_match("~@font-face\{font-family:'Cinzel';font-style:normal;font-weight:800;font-display:swap;src:url\(/assets/fonts/cinzel-latin\.woff2\?v=[\w]+\) format\('woff2'\)~", $css) === 1
    && is_file($ROOT . '/assets/fonts/cinzel-latin.woff2'));

/* ---- 5. the keypad script ------------------------------------------------------ */
section('keypad dots, hint, OK key');
$js = keypadJs($page);
check('keypad script found', $js !== '');
check('draw() no longer loops to the fixed max() (len||6) nor dims spare dots',
    !preg_match('/function draw\(\)\{[^}]*i<max\(\)/', $js) && !str_contains($js, 'opacity:.35'));
check('draw(): exactly len dots, else Math.max(4, digits typed)', str_contains($js, 'b=len||Math.max(4,n)'));
check('OK key: always shown on the remembered-phone lock (main.lk-main) only; the code door keeps hiding it for a known length',
    str_contains($js, "okb=keys.querySelector('[data-k=\"ok\"]'),okAll=!!f.closest('.lk-main')")
    && str_contains($js, "if(okb&&!okAll)okb.style.visibility=len?'hidden':'';"));
check('OK before the PIN is long enough sends nothing (send() still refuses a short PIN)', str_contains($js, 'function send(){if(busy||inp.value.length<(len||4))return;'));
check('OK too early on the lock: the dots nudge (own keyframes) and the hint says what is missing (data-s)',
    str_contains($js, "function nudge(){say('data-s');dots.classList.remove('lk-nudge');void dots.offsetWidth;dots.classList.add('lk-nudge');}")
    && str_contains($js, "else if(k==='ok'){if(okAll&&inp.value.length<(len||4))nudge();else send();return;}"));
check('the most digits stays 6 (an unknown length still opens by itself at 6)', str_contains($js, 'function max(){return len||6;}')
    && str_contains($js, 'if(inp.value.length===max())send();'));
check('hint: shown with the keypad, data-t while typing, data-c once sent',
    str_contains($js, "hint=f.querySelector('.lk-hint')") && str_contains($js, 'if(hint)hint.hidden=false')
    && str_contains($js, "function say(a){if(hint)hint.textContent=hint.getAttribute(a)||'';}")
    && preg_match("/function draw\(\)\{[^}]*say\('data-t'\);\}/", $js) === 1 && preg_match("/function send\(\)\{[^}]*say\('data-c'\);/", $js) === 1);
check('date in Nepali: week days, months and Devanagari digits ("बिहीबार, ३ डिसेम्बर")',
    str_contains($js, "'आइतबार','सोमबार','मङ्गलबार','बुधबार','बिहीबार','शुक्रबार','शनिबार'") && str_contains($js, "'डिसेम्बर'")
    && str_contains($js, "'०१२३४५६७८९'") && str_contains($js, "d.textContent=W[n.getDay()]+', '+dv(n.getDate())+' '+M[n.getMonth()]"));
check('typed digits go nowhere while the other-ways sheet is open', str_contains($js, "if(document.querySelector('.lk-more[open]'))return;"));

$node = trim((string) @shell_exec('node --version 2>&1'));
$hasNode = preg_match('/^v\d+/', $node) === 1;
if ($js === '' || !$hasNode) {
    skip('node not found: the keypad is checked by text only');
} else {
    $harness = 'const SRC=' . json_encode($js) . ";\n" . <<<'JS'
function run(len, seq, lock = true) {
  const timers = [], handlers = {};
  let submitted = 0, nudged = 0;
  const okb = {style: {}};
  const keys = {hidden: true, querySelector: s => s === '[data-k="ok"]' ? okb : null, addEventListener: (t, fn) => { handlers[t] = fn; }};
  const dots = {hidden: true, innerHTML: '', offsetWidth: 0, classList: {add(c) { if (c === 'lk-nudge') nudged++; }, remove() {}}};
  const inp = {value: '', type: 'password', removeAttribute() {}};
  const hint = {hidden: true, textContent: '', getAttribute: a => ({'data-t': 'T', 'data-c': 'C', 'data-s': 'S'})[a] || null};
  const parts = {'input[name="qk_val"]': inp, '.lk-dots': dots, '.lk-keys': keys, '.lk-hint': hint, 'label': {hidden: false}, 'button.btn': {hidden: false}};
  const form = {hidden: false, getAttribute: a => a === 'data-len' ? len : null, querySelector: s => parts[s] || null, closest: s => (lock && s === '.lk-main' ? {} : null), submit() { submitted++; }};
  const doc = {getElementById: () => null, querySelector: () => null, querySelectorAll: s => s === 'form[data-qk-form="pin"]' ? [form] : [],
               addEventListener() {}, body: {classList: {add() {}}}};
  new Function('document', 'window', 'navigator', 'setTimeout', 'setInterval', SRC)(doc, {addEventListener() {}}, {}, fn => { timers.push(fn); }, () => 0);
  const n = re => (dots.innerHTML.match(re) || []).length;
  const out = {start: n(/<i/g), ok: okb.style.visibility !== 'hidden', dim: /opacity/.test(dots.innerHTML), hintShown: hint.hidden === false, hint: hint.textContent, steps: []};
  for (const k of seq) {
    handlers.click({target: {closest: () => ({getAttribute: () => k})}});
    timers.splice(0).forEach(f => f());
    out.steps.push({k, dots: n(/<i/g), on: n(/class="on"/g), sent: submitted, hint: hint.textContent, nudged});
  }
  out.ok = out.ok && okb.style.visibility !== 'hidden';
  out.dim = out.dim || /opacity/.test(dots.innerHTML);
  return out;
}
console.log(JSON.stringify({
  four:  run('4', ['1', '2', '3', '4']),
  early: run('4', ['1', '2', 'ok']),
  six:   run('6', ['1', '2', '3', '4', '5', '6']),
  unk4:  run('0', ['1', '2', '3', '4', '5', 'x', 'ok']),
  unk6:  run('0', ['1', '2', '3', '4', '5', '6']),
  unk3:  run('0', ['1', '2', '3', 'ok']),
  none:  run(null, ['1']),
  door4: run('4', ['1', '2', 'ok', '3', '4'], false),
  door0: run('0', ['1', '2', '3', 'ok'], false),
  early6: run('6', ['1', '2', '3', '4', 'ok', '5'])
}));
JS;
    $r = nodeJson($harness, 'keypad');
    check('the keypad script runs in node', is_array($r), is_array($r) ? '' : substr((string) $r, 0, 200));
    if (is_array($r)) {
        $st = static fn(array $run, int $i, string $k): int|string => $run['steps'][$i][$k] ?? -1;
        $f = $r['four'];
        check('4-digit PIN: 4 dots from the start, OK key shown, hint shown with its text', $f['start'] === 4 && $f['ok'] === true && $f['hintShown'] === true && $f['hint'] === 'T', "start={$f['start']}");
        check('4-digit PIN: 3 typed = 4 dots, 3 filled, not sent, hint unchanged', $st($f, 2, 'dots') === 4 && $st($f, 2, 'on') === 3 && $st($f, 2, 'sent') === 0 && $st($f, 2, 'hint') === 'T');
        check('4-digit PIN: the 4th digit opens it by itself and the hint says "checking"', $st($f, 3, 'sent') === 1 && $st($f, 3, 'hint') === 'C');
        $e = $r['early'];
        check('4-digit PIN: OK after 2 digits sends nothing', $st($e, 2, 'sent') === 0 && $st($e, 2, 'dots') === 4 && $st($e, 2, 'on') === 2 && $e['ok'] === true);
        check('4-digit PIN: OK after 2 digits nudges the dots and the hint says "enter all 4" (S)', $st($e, 2, 'nudged') === 1 && $st($e, 2, 'hint') === 'S' && $st($e, 1, 'nudged') === 0);
        $e6 = $r['early6'];
        check('6-digit PIN: OK after 4 digits nudges (no send); the next digit puts the normal hint back', $st($e6, 4, 'sent') === 0 && $st($e6, 4, 'nudged') === 1
            && $st($e6, 4, 'hint') === 'S' && $st($e6, 5, 'hint') === 'T');
        $d4 = $r['door4'];
        check('code door 4-digit form (not the lock): OK key hidden as before, opens by itself at 4, never nudges',
            $d4['ok'] === false && $st($d4, 2, 'sent') === 0 && $st($d4, 2, 'nudged') === 0 && $st($d4, 4, 'sent') === 1);
        $d0 = $r['door0'];
        check('code door, length not known: OK key shown; OK with 3 digits sends nothing and does not nudge', $d0['ok'] === true && $st($d0, 3, 'sent') === 0 && $st($d0, 3, 'nudged') === 0);
        $s = $r['six'];
        check('6-digit PIN: 6 dots, opens by itself at 6 (not before)', $s['start'] === 6 && $st($s, 4, 'sent') === 0 && $st($s, 5, 'sent') === 1);
        $u = $r['unk4'];
        check('unknown length: 4 dots to start, OK key shown, no dimmed dots', $u['start'] === 4 && $u['ok'] === true && $u['dim'] === false, "start={$u['start']}");
        check('unknown length: 4 typed = 4 dots all filled, waits for OK', $st($u, 3, 'dots') === 4 && $st($u, 3, 'on') === 4 && $st($u, 3, 'sent') === 0);
        check('unknown length: a 5th digit adds a 5th dot', $st($u, 4, 'dots') === 5 && $st($u, 4, 'on') === 5);
        check('unknown length: delete takes the dot away again (back to 4)', $st($u, 5, 'dots') === 4 && $st($u, 5, 'on') === 4);
        check('unknown length: OK sends 4 digits', $st($u, 6, 'sent') === 1 && $st($u, 6, 'hint') === 'C');
        $u6 = $r['unk6'];
        check('unknown length: the 6th digit = 6 dots and opens by itself', $st($u6, 5, 'dots') === 6 && $st($u6, 5, 'sent') === 1 && $st($u6, 4, 'sent') === 0);
        check('unknown length: OK with 3 digits sends nothing (a PIN is 4+) and nudges', $st($r['unk3'], 3, 'sent') === 0 && $st($r['unk3'], 3, 'dots') === 4 && $st($r['unk3'], 3, 'nudged') === 1);
        check('no data-len at all = unknown length (4 dots, OK shown)', $r['none']['start'] === 4 && $r['none']['ok'] === true);
    }
}

/* ---- 5b. the sheet script: dialog, Close, Esc, focus ---------------------------- */
section('other-ways sheet script');
$sj = scriptWith($page, ['details.lk-more', 'data-lk-close']);
check('sheet script found, after the keypad script', $sj !== '' && strpos($page, $sj) > strpos($page, $js));
check('sheet script: dialog role + label, Close shown, Esc closes, Tab stays inside',
    str_contains($sj, "l.setAttribute('role','dialog')") && str_contains($sj, "l.setAttribute('aria-modal','true')")
    && str_contains($sj, "l.setAttribute('aria-labelledby','lkShT')") && str_contains($sj, 'x.hidden=false')
    && str_contains($sj, "e.key==='Escape'") && str_contains($sj, "e.key!=='Tab'"));
if ($sj === '' || !$hasNode) {
    skip('node not found: the sheet script is checked by text only');
} else {
    $sh = 'const SRC=' . json_encode($sj) . ";\n" . <<<'JS'
let focused = '';
const kh = {}, dh = {}, xh = {}, attrs = {};
const s = {focus() { focused = 'summary'; }};
const a1 = {focus() { focused = 'a1'; }};
const x = {hidden: true, addEventListener: (t, fn) => { xh[t] = fn; }, focus() { focused = 'x'; }};
const l = {tabIndex: 0, setAttribute(k, v) { attrs[k] = v; }, focus() { focused = 'links'; }, querySelectorAll: () => [a1, x], contains: e => e === a1 || e === x || e === l};
const d = {open: false, querySelector: q => ({'summary': s, '.links': l, '[data-lk-close]': x})[q] || null, addEventListener: (t, fn) => { dh[t] = fn; }};
const doc = {querySelector: q => q === 'details.lk-more' ? d : null, addEventListener: (t, fn) => { kh[t] = fn; },
             get activeElement() { return ({links: l, a1: a1, x: x, summary: s})[focused] || null; }};
new Function('document', SRC)(doc);
const r = {role: attrs.role || '', modal: attrs['aria-modal'] || '', label: attrs['aria-labelledby'] || '', tab: l.tabIndex, closeShown: x.hidden === false};
let pd = 0;
const ev = (k, sh) => ({key: k, shiftKey: !!sh, preventDefault() { pd++; }});
kh.keydown(ev('Escape')); r.escWhileShut = d.open === false && pd === 0;
d.open = true; dh.toggle(); r.focusOnOpen = focused;
focused = 'x'; kh.keydown(ev('Tab')); r.tabWrap = focused;
focused = 'a1'; kh.keydown(ev('Tab', true)); r.shiftTabWrap = focused;
kh.keydown(ev('Escape')); r.openAfterEsc = d.open; r.focusAfterEsc = focused;
d.open = true; dh.toggle(); xh.click({preventDefault() {}}); r.openAfterClose = d.open; r.focusAfterClose = focused;
console.log(JSON.stringify(r));
JS;
    $r = nodeJson($sh, 'sheet');
    check('the sheet script runs in node', is_array($r), is_array($r) ? '' : substr((string) $r, 0, 200));
    if (is_array($r)) {
        check('the sheet becomes a labelled modal dialog and the Close button shows', $r['role'] === 'dialog' && $r['modal'] === 'true' && $r['label'] === 'lkShT' && $r['tab'] === -1 && $r['closeShown'] === true);
        check('Esc with the sheet shut does nothing', $r['escWhileShut'] === true);
        check('opening moves focus into the sheet', $r['focusOnOpen'] === 'links');
        check('Tab / Shift+Tab wrap inside the sheet', $r['tabWrap'] === 'a1' && $r['shiftTabWrap'] === 'x');
        check('Esc closes it and focus goes back to the button', $r['openAfterEsc'] === false && $r['focusAfterEsc'] === 'summary');
        check('Close closes it and focus goes back to the button', $r['openAfterClose'] === false && $r['focusAfterClose'] === 'summary');
    }
}

/* ---- 6. the other accounts ------------------------------------------------------ */
section('6-digit PIN + pattern, PIN of unknown length, no PIN, a mobile-number username');
if (QuickUnlock::pinLenReady()) {
    $p6 = draw($CUR, $GET, deviceCookie($ids['zzmc1-lock6']));
    check('6-digit PIN + pattern: data-len="6" and the PIN form starts hidden (pattern first)',
        str_contains(pinTag($p6), 'data-qk-form="pin" data-len="6" hidden'), pinTag($p6));
    check('6-digit PIN + pattern: the recovery button is there too', lkMore($p6) !== null && str_contains($p6, 'data-qk-form="pattern"'));
    check('6-digit PIN: the hint says 6 digits', hintAttr($p6, 'data-t') === '६ अङ्कको PIN हाल्नुहोस् · Enter 6-digit PIN', hintAttr($p6, 'data-t'));
    check('6-digit PIN: OK too early says "all 6 digits"', hintAttr($p6, 'data-s') === 'पहिले ६ अङ्क पूरा गर्नुहोस् · Enter all 6 digits first', hintAttr($p6, 'data-s'));
    $pOld = draw($CUR, $GET, deviceCookie($ids['zzmc1-lockold']));
    check('PIN of unknown length (pin_len NULL): data-len="0" (the keypad grows from 4 dots + OK)', str_contains(pinTag($pOld), 'data-qk-form="pin" data-len="0"'), pinTag($pOld));
    check('PIN of unknown length: the hint asks for the PIN, then OK', hintAttr($pOld, 'data-t') === 'PIN हाल्नुहोस्, अनि OK · Enter PIN, then OK', hintAttr($pOld, 'data-t'));
    check('PIN of unknown length: OK too early says "at least 4 digits"', hintAttr($pOld, 'data-s') === 'कम्तीमा ४ अङ्क चाहिन्छ · At least 4 digits', hintAttr($pOld, 'data-s'));
} else {
    skip('admins.pin_len missing: 6-digit / unknown-length forms');
}
$pPw = draw($CUR, $GET, deviceCookie($ids['zzmc1-lockpw']));
$mPw = lkMore($pPw);
check('no PIN / pattern: the lock screen draws without a PIN form (and no hint)', str_contains($pPw, 'id="lkClock"') && pinTag($pPw) === '' && !str_contains($pPw, 'class="lk-hint"'));
check('no PIN / pattern: the box still holds "Password or another account" + "Remove from this phone" (and no PIN recovery)',
    $mPw !== null && str_contains($mPw[1], $otherUrl) && str_contains($mPw[1], 'forget=1&amp;other=1')
    && !str_contains($mPw[1], 'lk-forgot') && !str_contains($mPw[1], 'recover.php'));
check('no PIN / pattern: the button reads "अर्को तरिका · Other ways" (no "forgot PIN")', $mPw !== null && trim(strip_tags($mPw[0])) === 'अर्को तरिका · Other ways', trim(strip_tags((string) ($mPw[0] ?? ''))));
$pMob = draw($CUR, $GET, deviceCookie($ids['9000077405']));
$cdMob = trim(CodeLogin::codeFor($ids['9000077405']));
$mobLike = preg_match('/^\+?[\d\s().-]{7,}$/', $cdMob) === 1;
check('mobile-number username: the pill shows the name and ' . ($mobLike ? 'no code (a mobile number is not shown as a code)' : "its code $cdMob"),
    str_contains($pMob, '<span class="lk-nm">ZZTEST mc1 lockmob</span>')
    && ($mobLike ? !str_contains($pMob, 'class="lk-cd"') && !str_contains(strip_tags((string) (preg_match('~<div class="who lk-who">.*?</div>~s', $pMob, $mm) ? $mm[0] : '')), '9000077405')
                 : str_contains($pMob, '<span class="lk-cd">' . htmlspecialchars($cdMob, ENT_QUOTES) . '</span>')), $cdMob);
$pFresh = draw($CUR, $GET, []);
$fMarkup = (string) preg_replace('~<style[^>]*>.*?</style>~s', '', $pFresh);
check('a phone that remembers nobody: the plain sign-in page, none of the lock look',
    str_contains($pFresh, 'name="mode" value="who"') && str_contains($fMarkup, '<main class="box" data-door="one">') && !str_contains($fMarkup, 'lk-brand')
    && !str_contains($fMarkup, 'lk-bar') && !str_contains($fMarkup, 'lk-wm') && !str_contains($pFresh, "font-family:'Cinzel'")
    && themeColor($pFresh) === '#0B1220', themeColor($pFresh));

/* ---- 7. gold and pixel looks ---------------------------------------------------- */
section('gold + pixel looks');
$pg = draw($CUR, $GET, deviceCookie($ids['zzmc1-lock4']), 'gold');
$gold = preg_match('~<style id="lt-gold">(.*?)</style>~s', $pg, $gm) === 1 ? $gm[1] : '';
check('gold: the button and rows take the gold colours', str_contains($gold, ':root.lt-gold body.lock .lk-more summary{border-color:rgba(226,182,80,.75);color:#E2B650}')
    && str_contains($gold, ':root.lt-gold body.lock .lk-more .links,:root.lt-gold body.lock .lk-more .links>*+*{border-color:'));
check('gold: the sheet\'s red row, Close button and brand bar take gold-look colours',
    str_contains($gold, ':root.lt-gold body.lock .lk-more .links a.lk-forget{color:#FFADB9;border-color:transparent}')
    && str_contains($gold, ':root.lt-gold body.lock .lk-more .lk-sh-x{border-color:rgba(226,182,80,.75);color:#E2B650}')
    && str_contains($gold, ':root.lt-gold body.lock .lk-bar{background:#C7982F}')
    && str_contains($gold, ':root.lt-gold body.lock .lk-more .lk-ic{color:#E2B650}'));
check('classic page carries no gold class or rule (the dark-mode sheet icons are plain :root[data-theme="dark"] rules)',
    !str_contains($page, 'lt-gold') && str_contains($css, ':root[data-theme="dark"] body.lock .lk-more .lk-ic{color:#9ABFFF}'));
$goldNew = (string) preg_replace('~/\*.*?\*/~s', '', implode("\n", preg_grep('/lk-more|lk-bar|lk-sh-|lk-brand|lk-wm|lk-who|lk-hint/', explode("\n", $gold)) ?: []));
check('gold: the new rules are colours only (no size / gap / layout)', $goldNew !== ''
    && preg_match('/(?<![-\w])(width|height|min-height|padding[-\w]*|margin[-\w]*|font-size|font|display|gap|grid[-\w]*|flex[-\w]*|line-height|position|inset|top|bottom|left|right)\s*:/i', $goldNew) === 0);
check('gold: same markup as classic (only the look block and class differ)',
    squash((string) preg_replace('~<style id="lt-gold">.*?</style>~s', '', str_replace('<html lang="ne" class="lt-gold">', '<html lang="ne">', $pg))) === squash($page));
$pp = draw($CUR, $GET, deviceCookie($ids['zzmc1-lock4']), 'pixel');
$pix = preg_match('~<style id="lt-pixel">(.*?)</style>~s', $pp, $pxm) === 1 ? $pxm[1] : '';
check('pixel: the button is a dark pill with the pixel blue icon', str_contains($pix, 'body.px.lock .lk-more summary{background:#1B1B20;border-color:#2C2D33;color:#E6E8EF}')
    && str_contains($pix, 'body.px.lock .lk-more summary svg{color:#A8C7FA}') && preg_match('/<body class="px lock\b/', $pp) === 1);
check('pixel: the sheet is dark, its rows light, the red row readable (#FFB4BC)',
    str_contains($pix, 'body.px.lock .lk-more .links{background:#141418;border-color:#2C2D33}')
    && str_contains($pix, 'body.px.lock .lk-more .links a,body.px.lock .lk-more .links .lk-forgot button{color:var(--ink)}')
    && str_contains($pix, 'body.px.lock .lk-more .links a.lk-forget{color:#FFB4BC}'));
check('pixel: the keys follow the lock\'s phone sizes (no fixed 76px of its own), keeps its own bar colour',
    preg_match('/body\.px \.qk \.lk-keys button\{[^}]*(?<![-\w])(width|height|font-size)\s*:/', $pix) === 0 && themeColor($pp) === '#0B1220', themeColor($pp));

echo "\n  $PASS passed, $FAIL failed" . ($SKIP > 0 ? ", $SKIP skipped" : '') . "\n";
exit($FAIL === 0 ? 0 : 1);
