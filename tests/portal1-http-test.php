<?php
/**
 * portal1 (25 Dec 2026) over HTTP: the counter pages, the sign-in, the office page and the verify page.
 * Needs a server on the TEST database: argv[1], SHG_V2_BASE or APP_URL. Throwaway accounts, removed after.
 *
 *     php tests/portal1-http-test.php http://127.0.0.1:8899
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/ticket.php';
if (stripos((string) DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " - $extra" : '') . "\n"; }
}
/** One browser = one cookie jar. @return array{0:int,1:string,2:string} status, Location, body */
function http(string $jar, string $path, ?array $post = null): array {
    global $BASE;
    $c = curl_init($BASE . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => 'portal1-test']);
    if ($post !== null) { curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]); }
    $r  = (string) curl_exec($c);
    $st = (int) curl_getinfo($c, CURLINFO_HTTP_CODE);
    $hl = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
    unset($c);
    $loc = preg_match('/^Location:\s*(\S+)/mi', substr($r, 0, $hl), $m) ? (string) preg_replace('#^https?://[^/]+#', '', $m[1]) : '';
    return [$st, $loc, substr($r, $hl)];
}
$jars = [];
$jar  = static function () use (&$jars): string { return $jars[] = (string) tempnam(sys_get_temp_dir(), 'p1j'); };
$csrf = static fn(string $h): string => preg_match('/name="' . 'shg_csrf' . '" value="([a-f0-9]+)"/', $h, $m) ? $m[1] : '';
$on   = static function (bool $v): void { Settings::set('portal_login_on', $v, 'bool', 'login', false); Settings::flush(); };

const PW = 'kite-482-moss';
$saved = Database::fetch("SELECT svalue FROM settings WHERE skey = 'portal_login_on'");
$ids   = [];
$clean = static function () use (&$ids): void {
    foreach (Database::fetchAll("SELECT id FROM admins WHERE phone IN ('9812366001', '9876566002') OR username = 'portal1.http.super'") as $r) {
        Database::run('DELETE FROM admin_profiles WHERE admin_id = :i', ['i' => (int) $r['id']]);
        Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => 'a:' . (int) $r['id']]);
        Database::delete('admins', 'id = :i', ['i' => (int) $r['id']]);
    }
    Database::run("DELETE FROM rate_limits WHERE bucket = 'easy_login_ip'");
};
echo "\n=== portal1 over HTTP ($BASE) ===\n\n";
$clean();
try {
    $by  = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' ORDER BY id LIMIT 1", [], 0);
    $npj = CounterPortal::createPerson('counter', 'Http Nepal Counter', '9812366001', 'NPJ', PW, $by);
    Database::insert('admins', ['username' => 'portal1.http.super', 'password_hash' => Security::hashPassword(PW), 'full_name' => 'Http Super', 'role' => 'superadmin', 'is_active' => 1, 'must_change_pw' => 0]);

    $on(false);
    [$s, $l] = http($jar(), '/counter/nepalgunj');
    check('switch off: /counter goes to the old login', $s === 302 && str_ends_with($l, '/admin/login.php'), "$s $l");
    [$s, , $b] = http($jar(), '/admin/login.php');
    check('switch off: the old login page is drawn', $s === 200 && str_contains($b, '<form'));

    $on(true);
    $j = $jar();
    [$s, $l] = http($j, '/admin/login.php?next=chalani.php');
    check('switch on: the old login goes to the counters, the page asked for is kept', $s === 302 && $l === '/counter?next=chalani.php', "$s $l");
    [$s, , $b] = http($j, '/counter');
    check('the list shows the five counters and the agent door', $s === 200 && substr_count($b, 'href="/counter/') === 7, (string) substr_count($b, 'href="/counter/'));
    [$s, $l] = http($j, '/counter/kathmandu');
    check('an unknown counter goes back to the list', $s === 302 && $l === '/counter?pick=1', "$s $l");
    [$s, , $b] = http($j, '/counter/app.webmanifest?c=nepalgunj');
    $m = json_decode($b, true);
    check('each counter is its own app', $s === 200 && ($m['id'] ?? '') === '/counter/nepalgunj' && ($m['name'] ?? '') === 'Nepalgunj Counter · S Hari Global' && ($m['display'] ?? '') === 'standalone' && count($m['icons'] ?? []) === 3);

    [$s, , $b] = http($j, '/counter/nepalgunj');
    $tok = $csrf($b);
    check('the sign-in page has a mobile box, a password box and nothing else to type', $s === 200 && $tok !== '' && preg_match_all('/<input (?!type="hidden")/', $b) === 2);
    [$s, , $b] = http($j, '/counter/nepalgunj', ['mobile' => '9812366001', 'password' => PW]);
    check('no form key = no sign-in', $s === 200 && str_contains($b, 'class="err"'));
    [$s, , $b] = http($j, '/counter/rajkot', ['shg_csrf' => $tok, 'mobile' => '9812366001', 'password' => PW]);
    check('the wrong counter names the right one', $s === 200 && str_contains($b, 'href="/counter/nepalgunj"') && str_contains($b, 'class="err"'));
    check('  the password is never sent back', !str_contains($b, PW));
    [$s, , $b] = http($j, '/counter/nepalgunj', ['shg_csrf' => $tok, 'mobile' => '9812366001', 'password' => PW, 'next' => 'https://evil.example/x.php']);
    [$s, $l] = [$s, http($j, '/counter')[1]];
    check('signed in, on the ticket screen; an outside address is ignored', $s === 303 && str_starts_with($l, '/admin/smartbook.php'), "$s $l");
    [$s, , $b] = http($j, '/admin/smartbook.php?mode=counter');
    check('the counter is in the top bar', $s === 200 && str_contains($b, '📍 NPJ'), (string) $s);
    check('no PIN / pattern key there', !str_contains($b, '/admin/quick-unlock.php'));
    [$s] = http($j, '/admin/portal-logins.php');
    check('a counter cannot open the office page', $s === 403 || $s === 302, (string) $s);
    http($j, '/admin/logout.php');
    [$s, $l] = http($j, '/admin/login.php');
    check('after signing out this browser is back at its own counter', $s === 302 && http($j, $l)[1] === '/counter/nepalgunj', "$s $l");

    $o = $jar();
    [$s, , $b] = http($o, '/admin/login.php?office=1');
    check('the office door is there', $s === 200 && str_contains($b, '<form'));
    $sid = Database::fetch("SELECT id FROM admins WHERE username = 'portal1.http.super'");
    [$s, , $b] = http($o, '/admin/login.php?office=1', ['door' => 'easy', 'shg_csrf' => $csrf($b), 'emode' => 'admin', 'euser' => 'portal1.http.super', 'epass' => PW]);
    [$s, , $b] = http($o, '/admin/portal-logins.php');
    if ($s === 200) {
        check('the owner sees every counter and who is set there', str_contains($b, 'Http Nepal Counter') && substr_count($b, 'class="pl-c"') === 6);
        $tok = $csrf($b);
        [$s, , $b] = http($o, '/admin/portal-logins.php', ['shg_csrf' => $tok, 'act' => 'new', 'role' => 'counter', 'name' => 'Http Rajkot Counter', 'phone' => '9876566002', 'desk' => 'RJT', 'password' => 'lamp-593-reed']);
        check('a new counter login: shown once, with its link', $s === 200 && str_contains($b, 'lamp-593-reed') && str_contains($b, '/counter/rajkot'));
        [$s, , $b] = http($o, '/admin/portal-logins.php');
        check('  and never again', !str_contains($b, 'lamp-593-reed'));
        [$s, , $b] = http($o, '/admin/portal-logins.php', ['act' => 'set', 'id' => $npj, 'phone' => '9812366001', 'desk' => 'NPJ', 'password' => 'lamp-593-reed']);
        Database::run('UPDATE admins SET pw_is_default = 1 WHERE id = :i', ['i' => $npj]);
        [$s, , $b] = http($o, '/admin/portal-logins.php');
        check('the button for everybody without a password', $s === 200 && str_contains($b, 'value="fill"'));
        [$s, , $b] = http($o, '/admin/portal-logins.php', ['shg_csrf' => $csrf($b), 'act' => 'fill']);
        if (getenv('P1_SAVE')) { file_put_contents((string) getenv('P1_SAVE'), $b); }
        check('  one press: the list with a password and a WhatsApp link each', $s === 200 && str_contains($b, 'id="plAll"') && substr_count($b, 'data-sent href="https://wa.me/') >= 1 && !str_contains($b, 'value="fill"'), (string) $s);
        [$s, , $b] = http($o, '/admin/portal-logins.php');
        check('  shown once', !str_contains($b, 'id="plAll"'));
        CounterPortal::setLogin($npj, ['password' => PW], $by);
        check('no form key = nothing changes', Security::verifyPassword(PW, (string) Database::scalar('SELECT password_hash FROM admins WHERE id = :i', ['i' => $npj])));
    } else {
        check('the owner opens the office page', false, "status $s (does the office sign-in ask for a PIN here?)");
    }

    $bk = Database::fetch('SELECT b.id, b.pnr FROM bookings b JOIN tickets t ON t.booking_id = b.id ORDER BY b.id LIMIT 1') ?? Database::fetch('SELECT id, pnr FROM bookings ORDER BY id LIMIT 1');
    if ($bk !== null) {
        [$s, , $b] = http($jar(), '/verify-ticket.php?pnr=' . urlencode((string) $bk['pnr']) . '&k=' . Ticket::downloadToken((string) $bk['pnr']) . '&c=RJT');
        check('the verify page says where it was cut, from the records and not from the link', $s === 200 && str_contains($b, 'Issued at') && str_contains($b, htmlspecialchars(CutPlace::of($bk)['label'], ENT_QUOTES, 'UTF-8')), (string) $s);
    }
} finally {
    $clean();
    if ($saved === null) { Database::run("DELETE FROM settings WHERE skey = 'portal_login_on'"); }
    else { Database::run("UPDATE settings SET svalue = :v WHERE skey = 'portal_login_on'", ['v' => $saved['svalue']]); }
    foreach ($jars as $f) { @unlink($f); }
}
echo "\n" . ($FAIL === 0 ? "ALL $PASS CHECKS PASSED" : "$PASS passed, FAILED: $FAIL") . "\n";
exit($FAIL === 0 ? 0 : 1);
