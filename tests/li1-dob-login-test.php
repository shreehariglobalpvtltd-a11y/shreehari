<?php
/** li1-dob-login-test.php (2 Jan 2027) - name + mobile + date of birth. Test databases only; needs --http=URL on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/doblogin.php';
require_once INCLUDE_PATH . '/agentpro.php';
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } }
if ($H === '') { exit("needs --http=\n"); }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok ? '' : ' - ' . mb_substr(preg_replace('/\s+/', ' ', is_string($x) ? strip_tags($x) : json_encode($x, 256)), 0, 300)) . "\n"; }
final class Br
{
    public string $jar; public int $code = 0; public string $url = '';
    public function __construct(public string $ua = 'Mozilla/5.0 (Windows NT 10.0) Chrome/140') { $this->jar = (string) tempnam(sys_get_temp_dir(), 'li1'); }
    public function go(string $p, mixed $f = null, array $hd = []): string
    {
        global $H; $c = curl_init($H . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_FOLLOWLOCATION => 1, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => $this->ua, CURLOPT_HTTPHEADER => $hd]);
        if ($f !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, is_array($f) ? http_build_query($f) : $f); }
        $r = (string) curl_exec($c); $this->code = (int) curl_getinfo($c, CURLINFO_HTTP_CODE); $this->url = (string) curl_getinfo($c, CURLINFO_EFFECTIVE_URL); return $r;
    }
    public function sign(string $m, int $p, string $mob, string $dob, string $pin = ''): string
    {
        $h = $this->go("/admin/login.php?m=$m&p=$p"); preg_match('/name="([^"]*csrf[^"]*)" value="([^"]*)"/i', $h, $q); [$y, $mo, $d] = explode('-', $dob);
        return $this->go('/admin/login.php', [$q[1] ?? 'x' => $q[2] ?? '', 'door' => 'dob', 'm' => $m, 'p' => $p, 'mob' => $mob, 'dd' => $d, 'mm' => $mo, 'yy' => $y, 'pin' => $pin]);
    }
    public function json(string $p, array $b): array { $t = json_decode($this->go('/api/csrf.php'), true)['data']['csrf'] ?? ''; return (array) json_decode($this->go($p, json_encode($b), ['Content-Type: application/json', 'X-CSRF-Token: ' . $t]), true); }
    public function in(): bool { $this->go('/admin/change-password.php'); return !str_contains($this->url, 'login.php'); }
}
$keys = ['login_dob_on', 'login_dob_super_pin_on', 'login_dob_one_device_on', 'login_password_free_on', 'login_easy_on', 'otp_on', 'otp_staff_on', 'portal_login_on'];
$was  = Database::fetchAll("SELECT * FROM settings WHERE skey IN ('" . implode("','", $keys) . "')");
$set  = static function (array $s): void { foreach ($s as $k => $v) { Settings::set($k, $v, 'bool', 'security'); } Settings::flush(); };
$calm = static function (): void { Database::run('DELETE FROM rate_limits'); };
$ids  = [];
$mk   = static function (string $u, string $n, string $r, string $ph, string $dob, string $pin = '') use (&$ids): int {
    Database::run('DELETE FROM admins WHERE username = :u', ['u' => $u]);
    $i = (int) Database::insert('admins', ['username' => $u, 'full_name' => $n, 'role' => $r, 'phone' => $ph ?: null, 'password_hash' => Security::hashPassword('Keep-' . $u), 'is_active' => 1, 'must_change_pw' => 0, 'pw_is_default' => 0]);
    if ($dob !== '') { AgentPro::saveCard($i, ['dob' => $dob], 1); }
    if ($pin !== '') { QuickUnlock::set($i, 'pin', $pin); }
    return $ids[] = $i;
};
$bell = static fn(string $t): int => (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE audience = 'admin' AND title LIKE :t", ['t' => $t . '%']);
try {
    $calm(); $set(['login_dob_on' => '0', 'login_dob_super_pin_on' => '1', 'login_dob_one_device_on' => '1', 'login_password_free_on' => '0', 'login_easy_on' => '1', 'otp_on' => '0', 'otp_staff_on' => '0']);
    $ag = $mk('li1a', 'Lione Agent', 'agent', '9000011111', '1990-05-17'); $no = $mk('li1n', 'Lione Nodob', 'agent', '9000011112', '');
    $ct = $mk('li1c', 'Lione Counter', 'counter', '9800011113', '1988-01-02'); $su = $mk('li1s', 'Lione Boss', 'superadmin', '9000011114', '1975-12-31', '7391');
    $b = new Br();
    check('switched off: the page of today', !str_contains($b->go('/admin/login.php'), '?m=agent') && !isset(json_decode($b->go('/api/pos-door.php'), true)['data']['people']));
    $r = $b->json('/api/pos-door.php', ['person' => $ag, 'mode' => 'agent', 'mobile' => '9000011111', 'dd' => '17', 'mm' => '5', 'yy' => '1990']);
    check('switched off: right details open nothing', empty($r['ok']) && !$b->in(), $r);
    check('who lacks a date is listed for the admin', array_column(array_filter(DobLogin::everyone(), static fn(array $p): bool => !DobLogin::complete($p)), 'id') !== [] && in_array($no, array_column(array_filter(DobLogin::everyone(), static fn(array $p): bool => !$p['dob']), 'id'), true));

    $set(['login_dob_on' => '1']);
    $h = $b->go('/admin/login.php'); check('three choices first, no name', substr_count($h, '?m=') === 3 && !str_contains($h, 'Lione'), $h);
    $h = $b->go('/admin/login.php?m=agent');
    check('the names of that mode only, short', str_contains($h, 'Lione A.') && !preg_match('/Lione [CBN]|Lione Agent/', $h), $h);
    $all = $h . $b->go('/admin/login.php?m=admin') . $b->go('/admin/login.php?m=counter') . $b->go("/admin/login.php?m=agent&p=$ag") . $b->go('/api/pos-door.php');
    check('no number and no date in any list', preg_match('/90000111|98000111|1990|1988|1975/', $all) === 0);
    $h = $b->sign('agent', $ag, '9000011111', '1990-05-18'); check('wrong date: refused, not said which', str_contains($h, DobLogin::NO) && !$b->in(), $h);
    $h = $b->sign('agent', $ag, '9000011112', '1990-05-17'); check('wrong number: the same words', str_contains($h, DobLogin::NO) && !$b->in(), $h);
    check("another mode's person, an unlisted person: refused", str_contains($b->sign('agent', $ct, '9800011113', '1988-01-02'), 'login.php') && !$b->in() && !str_contains((string) json_encode($b->json('/api/pos-door.php', ['person' => $no, 'mode' => 'agent', 'mobile' => '9000011112', 'dd' => '', 'mm' => '', 'yy' => ''])), '"ok":true') && !$b->in());
    $calm(); $n0 = $bell('नयाँ उपकरण'); $b->sign('agent', $ag, '+91 90000-11111', '1990-05-17');
    check('both right: in, no password, PIN or code', $b->in() && !str_contains($b->url, 'step='), $b->url);
    check('the admin has one notice of the new device', $bell('नयाँ उपकरण') === $n0 + 1);
    $body = (string) Database::scalar("SELECT body FROM notifications WHERE audience = 'admin' ORDER BY id DESC LIMIT 1", [], ''); check('the notice has no number and no date of birth', !preg_match('/9000011111|1990/', $body), $body);
    $s = Database::fetch('SELECT * FROM admin_sessions WHERE admin_id = :i AND ended_at IS NULL', ['i' => $ag]);
    $tok = static function (Br $q, string $u): array { preg_match('/name="([^"]*csrf[^"]*)" value="([^"]*)"/i', $q->go($u), $m); return [$m[1] ?? 'x' => $m[2] ?? '']; };
    $b->go('/admin/pin-setup.php?offer=1', $tok($b, '/admin/pin-setup.php?offer=1') + ['qk_kind' => 'pin', 'pin' => '7392', 'pin2' => '7392']); $b->go('/admin/quick-unlock.php', $tok($b, '/admin/quick-unlock.php') + ['action' => 'set_pin', 'pin' => '7392', 'pin2' => '7392']); $b->go('/admin/setup.php', $tok($b, '/admin/setup.php') + ['action' => 'save', 'pin' => '7392', 'pin2' => '7392', 'sec_q' => 'own', 'sec_own' => 'My first school?', 'sec_a' => 'abcdef']); check('number and date of birth never plant a PIN', !QuickUnlock::status($ag)['pin']);
    check('...nor pass for a proof when the password is changed', (new ReflectionMethod('Auth', 'viaOtpFor'))->invoke(null, 'dob', ['must_change_pw' => 1]) === false);
    check('it stays signed in (two years, moving on with use)', $s !== null && strtotime((string) $s['remember_until']) > time() + 700 * 86400, $s);
    Database::run('UPDATE admin_sessions SET last_seen = :t WHERE admin_id = :i', ['t' => date('Y-m-d H:i:s', time() - 86400 * 20), 'i' => $ag]); $b->go('/admin/index.php'); check('20 quiet days later: still in, no PIN asked', $b->in() && !str_contains($b->url, 'quick'), $b->url);

    $p = new Br('Mozilla/5.0 (Linux; Android 14) Chrome/140 Mobile');
    $r = $p->json('/api/pos-door.php', ['person' => $ag, 'mode' => 'agent', 'mobile' => '9000011111', 'dd' => '17', 'mm' => '05', 'yy' => '1990']); check('the same from the ticket POS', !empty($r['ok']) && $p->in(), $r);
    sleep(1); Database::run('UPDATE admin_sessions SET last_seen = last_seen'); for ($i = 0; $i < 34 && $b->in(); $i++) { sleep(1); }
    check('the first device is signed out by the second (within 30 s)', !$b->in() && $p->in());
    check('the person has one open device', (int) Database::scalar('SELECT COUNT(*) FROM admin_sessions WHERE admin_id = :i AND ended_at IS NULL', ['i' => $ag]) === 1);

    $calm(); $x = new Br(); $n0 = $bell('लगइन रोकियो'); for ($i = 0; $i < 5; $i++) { $h = $x->sign('agent', $ag, '9000011111', '1991-01-0' . ($i + 1)); }
    check('five wrong tries: wait', str_contains($h, '१५ मिनेट'), $h); check('...the admin has one notice', $bell('लगइन रोकियो') === $n0 + 1);
    $h = $x->sign('agent', $ag, '9000011111', '1990-05-17'); check('...and right details wait too', !$x->in() && str_contains($h, '१५ मिनेट'), $h);
    check('the device that is in stays in', $p->in()); $p->go('/admin/logout.php'); $p->sign('agent', $ag, '9000011111', '1990-05-17'); check("a stranger's wrong tries do not pause the person's own device", $p->in());
    for ($k = 0; $k < 2; $k++) { Database::run("DELETE FROM rate_limits WHERE bucket IN ('dob_login','easy_login_ip')"); for ($i = 0; $i < 5; $i++) { $x->sign('agent', $ag, '9000011111', '1992-0' . ($k + 1) . '-0' . ($i + 1)); } }
    Database::run("DELETE FROM rate_limits WHERE bucket IN ('dob_login','easy_login_ip')"); $x->sign('agent', $ag, '9000011111', '1990-05-17'); check('15 wrong tries in a day: a strange browser is shut out until tomorrow', !$x->in());
    Database::run("DELETE FROM rate_limits WHERE bucket IN ('dob_login','easy_login_ip')"); $p->go('/admin/logout.php'); $p->sign('agent', $ag, '9000011111', '1990-05-17'); check("...the person's own device is not", $p->in());

    $calm(); $s1 = new Br(); $h = $s1->sign('admin', $su, '9000011114', '1975-12-31'); check('the superadmin: number and date alone do not open it', !$s1->in() && str_contains($h, 'PIN'), $h);
    $s1->sign('admin', $su, '9000011114', '1975-12-31', '7391'); check('...with the PIN they do', $s1->in());
    $calm(); $set(['login_dob_super_pin_on' => '0']); $s2 = new Br(); $s2->sign('admin', $su, '9000011114', '1975-12-31'); check("...unless the owner switched that step off", $s2->in()); $set(['login_dob_super_pin_on' => '1']);

    $t2 = $mk('li1b', 'Lione Adhikari', 'agent', '9000011119', '1990-05-17'); $nm = array_column(DobLogin::people('agent'), 'name'); check('two people with one short name show their whole names', in_array('Lione Agent', $nm, true) && in_array('Lione Adhikari', $nm, true), $nm); Database::update('admins', ['is_active' => 0], 'id = :i', ['i' => $t2]);
    $calm(); $c = new Br(); $c->sign('counter', $ct, '9800011113', '1988-01-02'); check('a counter person is in', $c->in());
    Database::update('admins', ['is_active' => 0], 'id = :i', ['i' => $ct]); for ($i = 0; $i < 34 && $c->in(); $i++) { sleep(1); } check('stopped by the admin: out, and gone from the list', !$c->in() && DobLogin::people('counter') === array_values(array_filter(DobLogin::people('counter'), static fn(array $q): bool => $q['id'] !== $ct)));
    $calm(); $o = new Br(); $h = $o->go('/admin/login.php?old=1&who=new'); check('the older ways are one tap away', str_contains($h, 'pick=counter') || str_contains($h, 'name="euser"'), $h);
    $h = $o->go('/admin/login.php?pw=1'); preg_match('/name="([^"]*csrf[^"]*)" value="([^"]*)"/i', $h, $q); $o->go('/admin/login.php', [$q[1] => $q[2], 'door' => 'easy', 'emode' => 'admin', 'euser' => 'li1n', 'epass' => 'Keep-li1n']); check('a person with no date still opens with the password', $o->in(), $o->url);
    check('one person, one number', !DobLogin::save($no, '1991-02-03', '9000011111', '91', $su)['ok'] && DobLogin::save($no, '1991-02-03', '9000011112', '91', $su)['ok']); Database::run('UPDATE ap_members SET dob = NULL WHERE admin_id = :i', ['i' => $no]);
    $a = new Br(); $a->sign('agent', $ag, '9000011111', '1990-05-17'); $a->go('/admin/login-people.php'); check('the details page is the superadmin\'s alone', $a->code === 403 || str_contains($a->url, 'login.php'), [$a->code, $a->url]);
    $h = $s2->go('/admin/login-people.php'); check('...who sees who is missing, and never a number or a date', str_contains($h, 'Lione Nodob') && !preg_match('/90000111|1990-|1975-/', $h), mb_substr($h, 0, 200));
    check('a wrong date in logs: never the value', (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE CONCAT_WS(' ', action, entity_id, old_value, new_value, detail, reason) LIKE '%1990-05%'", [], 0) === 0);
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @' . $e->getLine()); } finally {
    foreach ($ids as $i) { foreach (['admin_sessions', 'admin_login_events', 'ap_members', 'admin_profiles'] as $t) { Database::run("DELETE FROM $t WHERE admin_id = :i", ['i' => $i]); } Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]); }
    Database::run("DELETE FROM settings WHERE skey IN ('" . implode("','", $keys) . "')"); foreach ($was as $w) { Database::insert('settings', $w); } Settings::flush(); $calm();
}
echo "\n$pass ok, $fail failed\n"; exit($fail === 0 ? 0 : 1);
