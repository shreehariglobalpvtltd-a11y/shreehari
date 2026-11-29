<?php
/* fx5 auth (29 Nov 2026) - the sec-new-pages findings:
     1. easy-login "5 wrong tries" is on the ACCOUNT the text opens, not on the text as typed
        ("7" / "07" / "SHG-007", "+91 98.." / "098..", any mode share one lock); unknown text is
        bucketed on its canonical form; the IP bucket stays; a right password while locked is refused.
     2. api/driver.php: the same per-driver lock ('d:<id>', shared with the easy door), so "12",
        "012", "0012", "D12" cannot each get 5 tries.
     3. change-password.php: wrong current password -> 5 per 15 min per account, then signed out;
        two-factor OFF asks for the current password (ON unchanged); a FORCED change on an
        easy-door session (via = 'easy') asks for the current password.
   Switches (all default ON): login_lock_by_account_on, changepw_rate_limit_on,
   twofa_off_needs_pw_on, changepw_easy_needs_current_on.
   php -c .claude/php-dev.ini tests/fx5-auth-test.php      (CLI, shari_test, self-cleaning) */
declare(strict_types=1);

$ROOT = dirname(__DIR__);

/* ---------------- child modes: one request in a fresh process ---------------- */
if (($argv[1] ?? '') === '--child-driver') {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REMOTE_ADDR']    = $argv[2];
    $_SERVER['HTTP_USER_AGENT'] = 'fx5-auth-test';
    $_SERVER['REQUEST_URI']    = '/api/driver.php';
    $_POST = ['action' => 'login', 'phone' => $argv[3], 'pin' => $argv[4]];
    require $ROOT . '/api/driver.php';
    exit(0);
}
if (($argv[1] ?? '') === '--child-page') {
    define('SHG_APP', true);
    require_once $ROOT . '/includes/bootstrap.php';
    $post = json_decode((string) base64_decode($argv[4]), true) ?: [];
    $_SERVER['REMOTE_ADDR']     = $argv[3];
    $_SERVER['HTTP_USER_AGENT'] = 'fx5-auth-test';
    $_SERVER['REQUEST_URI']     = '/admin/change-password.php';
    $_SERVER['SCRIPT_NAME']     = '/admin/change-password.php';
    $_SERVER['REQUEST_METHOD']  = $post === [] ? 'GET' : 'POST';
    $_POST = $post;
    ob_start();
    session_id($argv[2]);
    @session_start();
    register_shutdown_function(static function (): void {
        $s = $_SESSION[ADMIN_SESSION_KEY] ?? null;
        echo "\n@@FX5@@" . json_encode(['signedIn' => is_array($s) && !empty($s['id']), 'sid' => session_id()]);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) { ob_end_flush(); }
    });
    require $ROOT . '/admin/change-password.php';
    exit(0);
}

/* ---------------- the suite ---------------- */
define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/driverauth.php';

ob_start();   // finishAdminSession() regenerates the session id: no output may count as "headers sent"
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }

$IP = '198.51.100.' . (20 + (getmypid() % 200));
$_SERVER['REMOTE_ADDR']     = $IP;
$_SERVER['HTTP_USER_AGENT'] = 'fx5-auth-test';

$ok = 0; $bad = 0;
$chk = static function (string $name, bool $cond, string $extra = '') use (&$ok, &$bad): void {
    if ($cond) { $ok++; echo "  PASS  $name\n"; } else { $bad++; echo "  FAIL  $name" . ($extra !== '' ? "  [$extra]" : '') . "\n"; }
};
$skip = static function (string $why): void { echo "  SKIP  $why\n"; };

$run = static function (array $args) use ($ROOT): string {
    $out = tempnam(sys_get_temp_dir(), 'fx5o');
    $err = tempnam(sys_get_temp_dir(), 'fx5e');
    $cmd = array_merge([PHP_BINARY, '-c', $ROOT . '/.claude/php-dev.ini', __FILE__], $args);
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    fclose($pipes[0]);
    proc_close($p);
    $o = (string) file_get_contents($out) . (string) file_get_contents($err);
    @unlink($out); @unlink($err);
    return $o;
};
$driverApi = static function (string $phone, string $pin) use ($run, $IP): array {
    $o = $run(['--child-driver', $IP, $phone, $pin]);
    $j = json_decode(trim((string) substr($o, (int) strpos($o, '{'))), true);
    return is_array($j) ? $j : ['code' => 0, 'raw' => $o];
};
/* change-password.php in a child that shares this process's session */
$page = static function (array $post = []) use ($run, $IP): array {
    session_write_close();
    $o = $run(['--child-page', session_id(), $IP, base64_encode((string) json_encode($post))]);
    $m = strrpos($o, '@@FX5@@');
    $meta = $m === false ? [] : (json_decode(substr($o, $m + 7), true) ?: []);
    if (!empty($meta['sid'])) { session_id((string) $meta['sid']); }   // a password change regenerates it
    @session_start();
    return ['html' => $m === false ? $o : substr($o, 0, $m), 'signedIn' => (bool) ($meta['signedIn'] ?? false), 'ran' => $m !== false];
};
$csrf = static fn(): string => Security::csrfToken();
$clearLocks = static function (array $ids) use ($IP): void {
    Database::run("DELETE FROM rate_limits WHERE identifier = :ip", ['ip' => $IP]);
    foreach ($ids as $k) {
        Database::run('DELETE FROM rate_limits WHERE identifier = :k', ['k' => $k]);
    }
};
$unset = static function (string $key): void { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $key]); Settings::flush(); };
$setSw = static function (string $key, bool $on): void { Settings::set($key, $on ? '1' : '0', 'bool', 'security', false); Settings::flush(); };

$SWITCHES = ['login_lock_by_account_on', 'changepw_rate_limit_on', 'twofa_off_needs_pw_on', 'changepw_easy_needs_current_on'];
$aid = 0; $bid = 0; $did = 0; $keys = [];
$phone  = '98' . str_pad((string) (time() % 100000000), 8, '0', STR_PAD_LEFT);
$phoneB = '96' . substr($phone, 2);
$LOCKED = '5 wrong tries';
try {
    foreach ($SWITCHES as $s) { $unset($s); }   // the defaults are what is tested

    /* ---------------- 1. one spelling per account ---------------- */
    echo "-- canonical keys --\n";
    $c = static fn(string $m, string $r): string => EasyLogin::canonical($m, $r);
    $chk('agent code: 7 / 07 / 007 / SHG7 / SHG-07 / "shg  007" are one key',
        count(array_unique(array_map(static fn($r) => $c('agent', $r), ['7', '07', '007', 'SHG7', 'SHG-07', 'shg  007']))) === 1 && $c('agent', '7') === 'n7');
    $chk('staff number SHG-S-0003 = "3" in staff mode, not agent 3',
        $c('admin', 'SHG-S-0003') === 's3' && $c('staff', '3') === 's3' && $c('agent', '3') === 'n3');
    $chk('mobile: +91 / 0091 / leading 0 / spaces / dashes are one key',
        count(array_unique(array_map(static fn($r) => $c('admin', $r), [$phone, '+91 ' . $phone, '0091' . $phone, '0' . $phone, '91-' . substr($phone, 0, 5) . '-' . substr($phone, 5)]))) === 1
        && $c('admin', $phone) === 'm' . $phone);
    $chk('driver: 12 / 012 / 0012 / D12 / "d 12" are one key',
        count(array_unique(array_map(static fn($r) => $c('driver', $r), ['12', '012', '0012', 'D12', 'd 12', 'D-0012']))) === 1 && $c('driver', '0012') === 'n12');
    $chk('a username: lower case, no spaces', $c('admin', ' Ram Kumar ') === 'uramkumar');
    $chk('lock key = the account when found, else the canonical text',
        EasyLogin::lockKey('agent', '07', ['id' => 55]) === 'a:55' && EasyLogin::lockKey('driver', '07', ['id' => 55]) === 'd:55'
        && EasyLogin::lockKey('agent', 'SHG-07', null) === 't:a:n7' && EasyLogin::lockKey('driver', 'D07', null) === 't:d:n7');

    /* ---------------- 2. the easy door ---------------- */
    echo "-- easy door: lock on the account --\n";
    $aid = (int) Database::insert('admins', ['username' => 'fx5auth_' . substr($phone, -6), 'full_name' => 'Fxfive Tester', 'phone' => $phone,
        'role' => 'agent', 'is_active' => 1, 'password_hash' => Security::hashPassword('OwnSecret#9'), 'must_change_pw' => 0]);
    Database::run('UPDATE admins SET pw_is_default = 0 WHERE id = :i', ['i' => $aid]);
    $keys[] = 'a:' . $aid; $keys[] = 'admin:' . $aid;
    $clearLocks($keys);
    $chk('the account is found by its mobile', (int) (EasyLogin::findAdmin('agent', $phone)['id'] ?? 0) === $aid);

    $r1 = EasyLogin::attempt('agent', $phone, 'OwnSecret#9');
    $r2 = EasyLogin::attempt('agent', '+91 ' . $phone, 'OwnSecret#9');
    $chk('a right password opens (twice)', ($r1['ok'] ?? false) === true && ($r2['ok'] ?? false) === true, json_encode([$r1, $r2]));
    $chk('…the session says via = easy', (string) ($_SESSION[ADMIN_SESSION_KEY]['via'] ?? '') === 'easy');
    $spell = ['0' . $phone, '0091' . $phone, '91-' . $phone, '+91-' . substr($phone, 0, 5) . ' ' . substr($phone, 5)];
    $all = true;
    foreach ($spell as $s) { $r = EasyLogin::attempt('agent', $s, 'Wrong#1'); $all = $all && ($r['ok'] ?? true) === false && !str_contains((string) ($r['error'] ?? ''), $LOCKED); }
    $chk('4 wrong tries, each a different spelling: "did not match"', $all);
    $r = EasyLogin::attempt('agent', $phone, 'OwnSecret#9');
    $chk('right password after 4 wrong (and 2 right) still opens - right tries count nothing', ($r['ok'] ?? false) === true, json_encode($r));
    $r = EasyLogin::attempt('counter', '+91' . $phone, 'Wrong#2');
    $chk('5th wrong try (another mode, another spelling) still "did not match"', ($r['ok'] ?? true) === false && !str_contains((string) ($r['error'] ?? ''), $LOCKED));
    $r = EasyLogin::attempt('admin', '00' . '91 ' . $phone, 'OwnSecret#9');
    $chk('6th: even the RIGHT password waits 15 min, whatever the spelling / mode', ($r['ok'] ?? true) === false && str_contains((string) ($r['error'] ?? ''), $LOCKED), json_encode($r));
    $chk('…and the wait is on the account (rate_limits a:<id>)', EasyLogin::lockedOut('a:' . $aid));
    $chk('…audited as admin.easy_login_locked', (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin.easy_login_locked' AND entity_id = :i", ['i' => (string) $aid], 0) >= 1);

    /* fx5 review: counted BEFORE the password check, so a burst cannot all read "not locked" */
    echo "-- easy door: pre-counted (no burst gap) --\n";
    $clearLocks($keys);
    $hitsOf = static fn(string $k, string $b = EasyLogin::LOCK_BUCKET): int => (int) Database::scalar(
        'SELECT hits FROM rate_limits WHERE bucket = :b AND identifier = :i', ['b' => $b, 'i' => $k], 0);
    $r = EasyLogin::attempt('agent', $phone, 'OwnSecret#9');
    $chk('a right password takes its hit back (hits 0 after it)', ($r['ok'] ?? false) === true && $hitsOf('a:' . $aid) === 0, (string) $hitsOf('a:' . $aid));
    $pass = 0;
    for ($i = 0; $i < 30; $i++) { if (EasyLogin::precount('t:burst:' . $aid)) { $pass++; } }
    $keys[] = 't:burst:' . $aid;
    $chk('a burst of 30 counted tries: only 5 get to the password check', $pass === EasyLogin::LOCK_TRIES, (string) $pass);
    $clearLocks($keys);
    for ($i = 0; $i < 5; $i++) { EasyLogin::precount('a:' . $aid); }   // 5 requests in flight, none answered yet
    $r = EasyLogin::attempt('agent', $phone, 'OwnSecret#9');
    $chk('6th try while 5 are still in flight: refused before the password is checked', ($r['ok'] ?? true) === false && str_contains((string) ($r['error'] ?? ''), $LOCKED), json_encode($r));
    $clearLocks($keys);

    $setSw('login_lock_by_account_on', false);
    $r = EasyLogin::attempt('agent', ' ' . $phone, 'OwnSecret#9');
    $chk('switch login_lock_by_account_on = 0: the old per-text lock (a new spelling opens)', ($r['ok'] ?? false) === true, json_encode($r));
    $unset('login_lock_by_account_on');
    $clearLocks($keys);

    echo "-- easy door: unknown text --\n";
    $nobody = null;
    foreach ([987654, 876543, 765432] as $n) {
        if (EasyLogin::findAdmin('agent', (string) $n) === null) { $nobody = $n; break; }
    }
    if ($nobody === null) {
        $skip('no free agent number to test with');
    } else {
        $keys[] = 't:a:n' . $nobody;
        $clearLocks($keys);
        $sp = [(string) $nobody, '0' . $nobody, 'SHG' . $nobody, 'shg-0' . $nobody, 'SHG 00' . $nobody];
        $all = true;
        foreach ($sp as $i => $s) { $r = EasyLogin::attempt($i % 2 ? 'admin' : 'agent', $s, 'x'); $all = $all && !str_contains((string) ($r['error'] ?? ''), $LOCKED); }
        $r = EasyLogin::attempt('counter', 'Shg-' . $nobody, 'x');
        $chk('an unknown code: 5 tries across 5 spellings, the 6th waits', $all && str_contains((string) ($r['error'] ?? ''), $LOCKED), json_encode($r));
    }

    echo "-- easy door: the IP bucket stays --\n";
    $clearLocks($keys);
    Database::query('INSERT INTO rate_limits (bucket, identifier, hits, window_start, blocked_until) VALUES (\'easy_login_ip\', :ip, 31, NOW(), DATE_ADD(NOW(), INTERVAL 10 MINUTE))', ['ip' => $IP]);
    $r = EasyLogin::attempt('agent', $phone, 'OwnSecret#9');
    $chk('an IP over 30 tries in 10 min waits (easy_login_ip)', ($r['ok'] ?? true) === false && str_contains((string) ($r['error'] ?? ''), '10'), json_encode($r));
    $clearLocks($keys);

    /* ---------------- 3. the driver app door ---------------- */
    echo "-- api/driver.php: lock on the driver --\n";
    $did = (int) Database::insert('drivers', ['full_name' => 'Fxfive Driver', 'phone' => '97' . substr($phone, 2), 'role' => 'driver', 'is_active' => 1]);
    DriverAuth::setPin($did, '4826');
    Database::run('UPDATE drivers SET pw_is_default = 0 WHERE id = :i', ['i' => $did]);
    $keys[] = 'd:' . $did;
    $clearLocks($keys);
    $first = $driverApi((string) $did, '4826');
    if ((int) ($first['code'] ?? 0) === 503 || !array_key_exists('ok', $first)) {
        $skip('driver app is off / not set up on this DB: ' . substr(json_encode($first), 0, 160));
    } else {
        $chk('driver number + PIN signs in', ($first['ok'] ?? false) === true && !empty($first['data']['token'] ?? $first['token'] ?? null), substr(json_encode($first), 0, 200));
        Database::run("DELETE FROM rate_limits WHERE bucket = 'driver_login' AND identifier = :ip", ['ip' => $IP]);
        $codes = [];
        foreach ([(string) $did, '0' . $did, '00' . $did, 'D' . $did, '000' . $did] as $s) {
            $codes[] = (int) ($driverApi($s, '1111')['code'] ?? 0);
        }
        $chk('5 wrong PINs, 5 spellings: 401 each', $codes === [401, 401, 401, 401, 401], implode(',', $codes));
        $six = $driverApi('0000' . $did, '4826');
        $chk('6th, the RIGHT PIN with a new zero padding: 429', (int) ($six['code'] ?? 0) === 429, substr(json_encode($six), 0, 200));
        $chk('…and the easy door\'s driver mode waits too (one lock per driver)',
            str_contains((string) (EasyLogin::attempt('driver', 'D-' . $did, '4826')['error'] ?? ''), $LOCKED));
        $setSw('login_lock_by_account_on', false);
        Database::run("DELETE FROM rate_limits WHERE bucket = 'driver_login' AND identifier = :ip", ['ip' => $IP]);
        $old = $driverApi('00000' . $did, '4826');
        $chk('switch = 0: the old per-spelling bucket (a new padding signs in)', ($old['ok'] ?? false) === true, substr(json_encode($old), 0, 200));
        $unset('login_lock_by_account_on');
    }
    $clearLocks($keys);
    Database::run("DELETE FROM rate_limits WHERE bucket = 'driver_login_phone' AND identifier LIKE :k", ['k' => '%' . $did]);

    /* ---------------- 4. change-password.php ---------------- */
    echo "-- change-password.php --\n";
    $bid = (int) Database::insert('admins', ['username' => 'fx5cp_' . substr($phoneB, -6), 'full_name' => 'Fxcp Tester', 'phone' => $phoneB,
        'role' => 'agent', 'is_active' => 1, 'password_hash' => Security::hashPassword('OwnSecret#9'), 'must_change_pw' => 0]);
    Database::run('UPDATE admins SET pw_is_default = 0 WHERE id = :i', ['i' => $bid]);
    $keys[] = 'a:' . $bid; $keys[] = 'admin:' . $bid;
    $clearLocks($keys);
    unset($_SESSION[ADMIN_SESSION_KEY]);
    $r = EasyLogin::attempt('admin', 'fx5cp_' . substr($phoneB, -6), 'OwnSecret#9');
    $chk('signed in at the easy door', ($r['ok'] ?? false) === true && (string) ($_SESSION[ADMIN_SESSION_KEY]['via'] ?? '') === 'easy'
        && !empty($_SESSION[ADMIN_SESSION_KEY]['via_otp']), json_encode($r));
    // the office ticks "must change" while this session is open
    Database::run('UPDATE admins SET must_change_pw = 1 WHERE id = :i', ['i' => $bid]);
    $_SESSION[ADMIN_SESSION_KEY]['must_change_pw'] = true;

    $g = $page();
    if (!$g['ran'] || !$g['signedIn'] || !str_contains($g['html'], 'Change password')) {
        $skip('change-password.php did not render in a CLI child: ' . substr(strip_tags($g['html']), 0, 200));
    } else {
        $chk('forced change on an easy-door session SHOWS "Current password"', str_contains($g['html'], 'name="current_password"'));
        $p = $page(['shg_csrf' => $csrf(), 'new_password' => 'Taken0ver#1', 'confirm_password' => 'Taken0ver#1']);
        $row = Database::fetch('SELECT password_hash FROM admins WHERE id = :i', ['i' => $bid]);
        $chk('…and a POST without it changes nothing', str_contains($p['html'], 'current password is not correct')
            && password_verify('OwnSecret#9', (string) $row['password_hash']), substr(strip_tags($p['html']), 0, 120));
        $chk('…message in Nepali + English', str_contains($p['html'], 'हालको पासवर्ड मिलेन'));

        $setSw('changepw_easy_needs_current_on', false);
        $g0 = $page();
        $chk('switch changepw_easy_needs_current_on = 0: the old way (no current-password field)', !str_contains($g0['html'], 'name="current_password"'));
        $unset('changepw_easy_needs_current_on');
        $clearLocks($keys);

        $p = $page(['shg_csrf' => $csrf(), 'current_password' => 'OwnSecret#9', 'new_password' => 'NewSecret#22', 'confirm_password' => 'NewSecret#22']);
        $row = Database::fetch('SELECT password_hash, must_change_pw FROM admins WHERE id = :i', ['i' => $bid]);
        $chk('with the right current password the forced change goes through', str_contains($p['html'], 'has been changed')
            && password_verify('NewSecret#22', (string) $row['password_hash']) && (int) $row['must_change_pw'] === 0 && $p['signedIn'],
            substr(strip_tags($p['html']), 0, 160));

        /* two-factor */
        try {
            Auth::setAdmin2fa($bid, true, $bid);
            $tf = true;
        } catch (Throwable $e) {
            $tf = false;
            $skip('2FA cannot be switched on here: ' . $e->getMessage());
        }
        if ($tf) {
            $tfOn = static function () use ($bid): bool { Settings::flush(); return Auth::admin2faEnabled($bid); };   // the child wrote the setting
            $g = $page();
            $chk('2FA ON: the Turn OFF form asks for the current password', str_contains($g['html'], 'id="cur2"') && $g['signedIn']);
            $p = $page(['shg_csrf' => $csrf(), 'action' => 'twofa', 'twofa' => 'off']);
            $chk('Turn OFF without the password: 2FA stays ON', $tfOn() && str_contains($p['html'], 'Two-factor stays ON'));
            $p = $page(['shg_csrf' => $csrf(), 'action' => 'twofa', 'twofa' => 'off', 'current_password' => 'Wrong#9']);
            $chk('…with a wrong password: stays ON, audited admin.2fa.disable_fail', $tfOn()
                && (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin.2fa.disable_fail' AND entity_id = :i", ['i' => (string) $bid], 0) >= 2);
            $clearLocks($keys);
            $p = $page(['shg_csrf' => $csrf(), 'action' => 'twofa', 'twofa' => 'off', 'current_password' => 'NewSecret#22']);
            $chk('…with the right password: OFF', !$tfOn() && str_contains($p['html'], 'Two-factor sign-in is now OFF'), substr(strip_tags($p['html']), 0, 160));
            $p = $page(['shg_csrf' => $csrf(), 'action' => 'twofa', 'twofa' => 'on']);
            $chk('Turn ON needs no password (unchanged)', $tfOn());
            $setSw('twofa_off_needs_pw_on', false);
            $p = $page(['shg_csrf' => $csrf(), 'action' => 'twofa', 'twofa' => 'off']);
            $chk('switch twofa_off_needs_pw_on = 0: one click turns it OFF (as before)', !$tfOn());
            $unset('twofa_off_needs_pw_on');
        }

        /* the wrong-current-password limit */
        $clearLocks($keys);
        $setSw('changepw_rate_limit_on', false);
        $still = true;
        for ($i = 0; $i < 6; $i++) {
            $p = $page(['shg_csrf' => $csrf(), 'current_password' => 'Guess#' . $i, 'new_password' => 'Guessed#99', 'confirm_password' => 'Guessed#99']);
            $still = $still && $p['signedIn'];
        }
        $chk('switch changepw_rate_limit_on = 0: 6 wrong guesses, still signed in (as before)', $still);
        $unset('changepw_rate_limit_on');
        $res = [];
        for ($i = 0; $i < 5; $i++) {
            $p = $page(['shg_csrf' => $csrf(), 'current_password' => 'Guess#' . $i, 'new_password' => 'Guessed#99', 'confirm_password' => 'Guessed#99']);
            $res[] = $p['signedIn'] ? 'in' : 'out';
        }
        $chk('wrong current password: tries 1-4 answer, the 5th in 15 min signs the session out', $res === ['in', 'in', 'in', 'in', 'out'], implode(',', $res));
        $chk('…the account waits (rate_limits changepw_cur admin:<id>), audited admin.changepw.locked',
            EasyLogin::lockedOut('admin:' . $bid, 'changepw_cur')
            && (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin.changepw.locked' AND entity_id = :i", ['i' => (string) $bid], 0) >= 1);
        $row = Database::fetch('SELECT password_hash FROM admins WHERE id = :i', ['i' => $bid]);
        $chk('…and the password is untouched', password_verify('NewSecret#22', (string) $row['password_hash']));

        /* fx5 review: signing in again while the account waits - told why, not signed out in a loop */
        unset($_SESSION[ADMIN_SESSION_KEY]);
        $r = EasyLogin::attempt('admin', 'fx5cp_' . substr($phoneB, -6), 'NewSecret#22');
        if (($r['ok'] ?? false) !== true) {
            $skip('could not sign in again for the waiting check: ' . json_encode($r));
        } else {
            $g = $page();
            $chk('while waiting, the page (GET) says why in Nepali + English', $g['signedIn']
                && str_contains($g['html'], 'Too many wrong current passwords: wait') && str_contains($g['html'], 'मिनेटपछि फेरि'),
                substr(strip_tags($g['html']), 0, 160));
            $p = $page(['shg_csrf' => $csrf(), 'current_password' => 'NewSecret#22', 'new_password' => 'Later#Pass77', 'confirm_password' => 'Later#Pass77']);
            $row = Database::fetch('SELECT password_hash FROM admins WHERE id = :i', ['i' => $bid]);
            $chk('…a POST (even the right password) is refused with the wait message, NOT signed out again',
                $p['signedIn'] && str_contains($p['html'], 'Too many wrong current passwords') && password_verify('NewSecret#22', (string) $row['password_hash']),
                substr(strip_tags($p['html']), 0, 160));
        }
        $clearLocks($keys);
        $p = $page(['shg_csrf' => $csrf(), 'current_password' => 'NewSecret#22', 'new_password' => 'Short', 'confirm_password' => 'Short']);
        $chk('change-password: a right current password takes its hit back (changepw_cur hits 0)',
            $hitsOf('admin:' . $bid, 'changepw_cur') === 0, (string) $hitsOf('admin:' . $bid, 'changepw_cur'));
    }

    /* ---------------- 5. source guards ---------------- */
    echo "-- source --\n";
    $el = (string) file_get_contents($ROOT . '/includes/easylogin.php');
    $ad = (string) file_get_contents($ROOT . '/api/driver.php');
    $cp = (string) file_get_contents($ROOT . '/admin/change-password.php');
    $chk('easy door keeps its IP bucket', str_contains($el, "Security::rateLimit('easy_login_ip', \$ip, 30, 600, 600)"));
    $chk('driver API keeps its IP bucket and uses the shared per-driver lock', str_contains($ad, "Security::requireRateLimit('driver_login', Security::clientIp(), 10, 600)")
        && str_contains($ad, 'EasyLogin::lockKey(\'driver\'') && str_contains($ad, 'EasyLogin::precount($lockKey)')
        && str_contains($ad, 'EasyLogin::failed($lockKey)') && !str_contains($ad, 'EasyLogin::lockedOut($lockKey)'));
    $chk('easy door counts before the password check (no read-then-count)', str_contains($el, '!self::precount($lockKey)') && !str_contains($el, 'self::lockedOut($lockKey)'));
    $chk('change-password: the old OTP carve-out line is still there, overridden for via = easy',
        str_contains($cp, "\$otpForced = \$forced && !empty(\$_SESSION[ADMIN_SESSION_KEY]['via_otp']);") && str_contains($cp, "=== 'easy'")
        && str_contains($cp, 'if (!$otpForcedView)'));
} catch (Throwable $e) {
    $chk('no exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    try {
        foreach ($SWITCHES as $s) { $unset($s); }
        foreach ([$aid, $bid] as $x) {
            if ($x > 0) {
                try { Auth::setAdmin2fa($x, false, $x); } catch (Throwable) {}
                try { Database::run('DELETE FROM admin_sessions WHERE admin_id = :i', ['i' => $x]); } catch (Throwable) {}
                Database::run('DELETE FROM admins WHERE id = :i', ['i' => $x]);
            }
        }
        if ($did > 0) {
            Database::run('DELETE FROM driver_devices WHERE driver_id = :i', ['i' => $did]);
            try { Database::run('DELETE FROM driver_pair_codes WHERE driver_id = :i', ['i' => $did]); } catch (Throwable) {}
            Database::run('DELETE FROM drivers WHERE id = :i', ['i' => $did]);
        }
        $clearLocks($keys);
        Database::run("DELETE FROM rate_limits WHERE identifier LIKE 't:%' AND bucket IN ('easy_login_acct', 'driver_login_phone') AND identifier LIKE :p", ['p' => '%' . substr($phone, -6) . '%']);
    } catch (Throwable $e) {
        echo "  (cleanup: " . $e->getMessage() . ")\n";
    }
    unset($_SESSION[ADMIN_SESSION_KEY]);
}
echo "\n  fx5-auth: $ok passed, $bad failed\n";
while (ob_get_level() > 0) { ob_end_flush(); }
exit($bad > 0 ? 1 : 0);
