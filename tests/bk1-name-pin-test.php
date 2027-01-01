<?php
/** bk1-name-pin-test.php (1 Jan 2027) - tap a name, type the PIN: only on a browser that person signed in on. Test databases only; needs --http=URL on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/quickunlock.php';
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } }
if ($H === '') { exit("needs --http=\n"); }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr(preg_replace('/\s+/', ' ', $x), 0, 300)) . "\n"; }
final class Br { public string $jar; public string $html = ''; public string $url = '';
    public function __construct() { $this->jar = (string) tempnam(sys_get_temp_dir(), 'bk1'); }
    public function go(string $p, ?array $f = null): string { global $H; $c = curl_init($H . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_FOLLOWLOCATION => 1, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140']);
        if ($f !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($f)); }
        $this->html = (string) curl_exec($c); $this->url = (string) curl_getinfo($c, CURLINFO_EFFECTIVE_URL); return $this->html; }
    public function send(array $f, string $get = '/admin/login.php'): string { $this->go($get); $x = (string) strstr($this->html, 'id="ef"'); preg_match_all('/<input type="hidden" name="([^"]+)"[^>]*? value="([^"]*)"/', (string) strstr($x, '</form>', true), $q, PREG_SET_ORDER); return $this->go('/admin/login.php', $f + array_column($q, 2, 1)); }
    public function in(): bool { global $H; $c = curl_init($H . '/admin/change-password.php'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140', CURLOPT_TIMEOUT => 60]); curl_exec($c); return curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200; }
    public function out(): void { $this->go('/admin/logout.php'); } }
$keys = ['login_password_free_on', 'login_easy_on', 'otp_on', 'otp_staff_on', 'login_one_door_on', 'login_people_pin_on', 'login_pick_pin_on', 'quick_unlock_on', 'staff_signout_hidden_on'];
$in = "'" . implode("','", $keys) . "'";
$was = Database::fetchAll("SELECT * FROM settings WHERE skey IN ($in)");
$set = static function (array $s): void { foreach ($s as $k => $v) { Settings::set($k, $v, 'string', 'security'); } Settings::flush(); };
$clean = static function (): void { Database::run("DELETE FROM rate_limits WHERE bucket REGEXP 'easy|quick|one_door|login|otp'"); };
$ids = [];
try {
    $clean(); $set(['login_password_free_on' => '0', 'login_easy_on' => '1', 'otp_on' => '0', 'otp_staff_on' => '0', 'login_one_door_on' => '1', 'login_people_pin_on' => '1', 'login_pick_pin_on' => '0', 'quick_unlock_on' => '1', 'staff_signout_hidden_on' => '0']);
    $mk = static function (string $u, string $n, string $r, string $pw, string $pin) use (&$ids): int { Database::run('DELETE FROM admins WHERE username = :u', ['u' => $u]);
        $i = (int) Database::insert('admins', ['username' => $u, 'full_name' => $n, 'role' => $r, 'password_hash' => Security::hashPassword($pw), 'is_active' => 1, 'must_change_pw' => 0, 'pw_is_default' => 0]); if ($pin !== '') { QuickUnlock::set($i, 'pin', $pin); } return $ids[] = $i; };
    $boss = $mk('bkboss', 'Bkboss Owner', 'superadmin', 'Malik-9182', '739151');
    $desk = $mk('bkdesk', 'Bkdesk Clerk', 'counter', 'Desk-9182', '4826');
    $nop  = $mk('bknop', 'Bknop Agent', 'agent', 'Agent-9182', '');

    $n = new Br(); $h = $n->go('/admin/login.php');
    check('a new browser shows no name and asks a password', !str_contains($h, 'Bkboss') && str_contains($h, 'name="epass"') && !str_contains($h, 'name="epin"'));
    $n->send(['eid' => $boss, 'epin' => '739151']); check('a new browser cannot use the PIN, even the right one', !$n->in(), $n->url);
    check('and the page does not say whose it is', !str_contains($n->html, 'Bkboss'));

    $b = new Br(); $b->send(['euser' => 'bkboss', 'epass' => 'Malik-9182']); check('password once: in', $b->in(), $b->url);
    $b->out(); $h = $b->go('/admin/login.php');
    check('next time: the name is chosen and only a PIN is asked', str_contains($h, 'Bkboss Owner') && str_contains($h, 'name="epin"') && !str_contains($h, 'name="epass"') && !str_contains($h, 'type="text"'));
    check('six boxes long, opens by itself', str_contains($h, 'data-len="6"'));
    $b->send(['epin' => '000000']); check('a wrong PIN stays out and says so', !$b->in() && str_contains($b->html, 'Wrong PIN') && str_contains($b->html, 'name="epin"'));
    $b->send(['epin' => '739151']); check('the PIN alone opens it', $b->in(), $b->url . strip_tags($b->html)); $b->out();

    $b->send(['euser' => 'bkdesk', 'epass' => 'Desk-9182'], '/admin/login.php?who=new'); check('someone else signs in on the same browser', $b->in(), $b->url . strip_tags($b->html)); $b->out();
    $h = $b->go('/admin/login.php'); check('the last person is chosen, the other is one tap away', preg_match('/name="eid" value="' . $desk . '"/', $h) === 1 && str_contains($h, 'who=' . $boss));
    $h = $b->go('/admin/login.php?who=' . $boss); check('tapping a name chooses it', preg_match('/name="eid" value="' . $boss . '"/', $h) === 1);
    $b->send(['epin' => '4826'], '/admin/login.php?who=' . $boss); check("one person's PIN does not open another", !$b->in());
    $b->send(['epin' => '739151'], '/admin/login.php?who=' . $boss); check('the right one does', $b->in(), $b->url); $b->out();
    $h = $b->go('/admin/login.php?who=' . $nop); check('an id that is not on this browser is not shown', !str_contains($h, 'Bknop'));

    $f = new Br(); file_put_contents($f->jar, "# Netscape HTTP Cookie File\n" . parse_url($H, PHP_URL_HOST) . "\tFALSE\t/admin/\tFALSE\t" . (time() + 9999) . "\tshg_qkl\t{$boss}_aaaaaaaaaa." . (time() + 9999) . '.' . str_repeat('a', 32) . "\n");
    $h = $f->go('/admin/login.php'); check('a made-up cookie shows nobody', !str_contains($h, 'Bkboss') && str_contains($h, 'name="epass"'));

    Database::update('admins', ['password_hash' => Security::hashPassword('Naya-9182')], 'id = :i', ['i' => $boss]);
    $h = $b->go('/admin/login.php?who=' . $boss); check('after a password change this browser asks the password again', !str_contains($h, 'Bkboss') && str_contains($h, 'Bkdesk'));
    $b->send(['eid' => $boss, 'epin' => '739151'], '/admin/login.php?who=new'); check('...and the PIN alone no longer opens it', !$b->in());

    for ($i = 0; $i < 5; $i++) { $b->send(['epin' => '9999']); } check('five wrong PINs: paused', str_contains($b->html, 'PIN is paused'), strip_tags($b->html));
    $b->send(['epin' => '4826']); check('the right PIN waits too', !$b->in());
    $b->send(['epass' => 'wrong-pw'], '/admin/login.php?who=' . $desk . '&pw=1'); check('password chosen and wrong: the password box stays', str_contains($b->html, 'name="epass"') && !$b->in());
    $b->send(['epass' => 'Desk-9182'], '/admin/login.php?who=' . $desk . '&pw=1'); check('the password still opens it', $b->in(), $b->url . strip_tags($b->html)); $b->out();

    $a = new Br(); $a->send(['euser' => 'bknop', 'epass' => 'Agent-9182']); check('no PIN yet: it is offered, with Skip', str_contains($a->url, 'pin-setup.php') && str_contains($a->html, 'value="skip"'), $a->url);
    $a->out(); $h = $a->go('/admin/login.php'); check('without a PIN: the name and a password box', str_contains($h, 'Bknop Agent') && str_contains($h, 'name="epass"'));
    $a->send(['epass' => 'Agent-9182']); check('offered once, not every time', $a->in() && !str_contains($a->url, 'pin-setup.php'), $a->url); $a->out();
    $a->go('/admin/login.php'); $a->send(['eforget' => $nop]); $h = $a->go('/admin/login.php'); check('a name can be taken off', !str_contains($h, 'Bknop'));

    /* review: 2-step code with a deep link, a tapped person who is gone, own name off */
    $w = new Br(); $w->send(['euser' => 'bkdesk', 'epass' => 'Desk-9182'], '/admin/login.php?who=new'); $w->out(); $w->send(['euser' => 'bkboss', 'epass' => 'Naya-9182'], '/admin/login.php?who=new'); $w->out(); $clean(); Database::run('UPDATE admins SET unlock_failed = 0, unlock_locked_until = NULL');
    Database::update('admins', ['password_hash' => Security::hashPassword('Feri-9182')], 'id = :i', ['i' => $boss]);
    $w->go('/admin/login.php', ['door' => 'easy', 'emode' => 'admin', 'eid' => $boss, 'epin' => '739151'] + (static function (string $h): array { preg_match('/name="([^"]*csrf[^"]*)" value="([^"]*)"/i', $h, $m); return [$m[1] => $m[2]]; })($w->go('/admin/login.php')));
    check("the person is no longer known here: the plain form, never another person's PIN box", !$w->in() && !str_contains($w->html, 'name="epin"') && str_contains($w->html, 'name="euser"') && str_contains($w->html, 'Bkdesk'), strip_tags($w->html));
    $h = $w->go('/admin/login.php'); $w->go('/admin/login.php', ['door' => 'easy', 'eforget' => $desk] + (static function (string $h): array { preg_match('/name="([^"]*csrf[^"]*)" value="([^"]*)"/i', $h, $m); return [$m[1] => $m[2]]; })($h)); check('the chosen person can take their own name off', str_contains($h, 'Remove my name') && !str_contains($w->html, 'Bkdesk'));
    $w->send(['euser' => 'bkdesk', 'epass' => 'Desk-9182']); $w->out(); $w->send(['epin' => '4826'], '/admin/login.php?next=change-password.php'); check('a deep link still wins after the PIN', $w->in() && str_contains($w->url, 'change-password'), $w->url); $w->out();
    Database::update('admins', ['is_active' => 0], 'id = :i', ['i' => $desk]); $h = $b->go('/admin/login.php'); check('a switched-off person is not shown', !str_contains($h, 'Bkdesk'));
    $set(['login_people_pin_on' => '0']); $a->send(['euser' => 'bknop', 'epass' => 'Agent-9182']); $a->out(); $h = $a->go('/admin/login.php'); check('switch off: the old page', str_contains($h, 'name="euser"') && !str_contains($h, 'Bknop'));
    $d = (new Br())->go('/admin/login.php?as=driver'); check('drivers keep their door', str_contains($d, 'name="emode" value="driver"') && str_contains($d, 'name="epass"'));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
foreach ($ids as $i) { Database::run('DELETE FROM admin_profiles WHERE admin_id = :i', ['i' => $i]); Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]); }
Database::run("DELETE FROM settings WHERE skey IN ($in)"); foreach ($was as $w) { Database::insert('settings', $w); } $clean();
echo "\n$pass ok, $fail failed\n"; exit($fail ? 1 : 0);
