<?php
/** lg1-simple-login-test.php (31 Dec 2026) - one username + password door: skip, WhatsApp "hi", CIN forgot, guessable passwords. Test databases only; needs --http=URL on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } }
if ($H === '') { exit("needs --http=\n"); }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr($x, 0, 400)) . "\n"; }
final class Lg { public string $jar; public string $html = ''; public string $url = '';
    public function __construct() { $this->jar = (string) tempnam(sys_get_temp_dir(), 'lg1'); }
    public function go(string $p, ?array $f = null, bool $json = false, string $tok = ''): string { global $H; $c = curl_init($H . $p);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_FOLLOWLOCATION => 1, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140', CURLOPT_COOKIELIST => 'FLUSH']);
        if ($f !== null) { curl_setopt($c, CURLOPT_POSTFIELDS, $json ? json_encode($f) : http_build_query($f)); if ($json) { curl_setopt($c, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'X-CSRF-Token: ' . $tok]); } }
        $this->html = (string) curl_exec($c); $this->url = (string) curl_getinfo($c, CURLINFO_EFFECTIVE_URL); return $this->html; }
    /** the form that carries mode=$m, with its own hidden fields */
    public function form(string $m, array $f = []): string { $h = [];
        foreach (preg_split('/<form/i', $this->html) ?: [] as $x) { if (str_contains($x, 'value="' . $m . '"')) { preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $x, $q, PREG_SET_ORDER); foreach ($q as $z) { $h[$z[1]] = html_entity_decode($z[2]); } break; } }
        return $this->go('/admin/login.php', $f + ['mode' => $m] + $h); }
    public function sign(string $u, string $p): string { $this->go('/admin/login.php'); preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', $this->html, $q, PREG_SET_ORDER); $h = array_column($q, 2, 1); return $this->go('/admin/login.php', ['euser' => $u, 'epass' => $p] + $h); }
    public function in(): bool { global $H; $c = curl_init($H . '/admin/change-password.php'); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0) Chrome/140', CURLOPT_TIMEOUT => 60]); curl_exec($c); return curl_getinfo($c, CURLINFO_RESPONSE_CODE) === 200; } }
$set = static function (array $s): void { foreach ($s as $k => $v) { Settings::set($k, $v, 'string', 'security'); } Settings::flush(); };
$keys = ['login_password_free_on', 'login_easy_on', 'login_default_pw_on', 'otp_on', 'otp_staff_on', 'otp_fail_open', 'whatsapp_enabled', 'forgot_office_on', 'company_cin', 'login_one_door_on', 'login_pick_pin_on'];
$was = Database::fetchAll("SELECT * FROM settings WHERE skey IN ('" . implode("','", $keys) . "')");
$clean = static function (): void { Database::run("DELETE FROM rate_limits WHERE bucket REGEXP 'easy|wa_verify|one_door|forgot|team_|otp|2fa|login'"); };
$ids = []; $hi = static function (string $purpose, string $from): void { Database::run('UPDATE wa_verify SET verified_at = NOW(), verified_from = :f WHERE purpose = :p ORDER BY id DESC LIMIT 1', ['f' => $from, 'p' => $purpose]); };
try {
    $clean(); $set(['login_password_free_on' => '0', 'login_easy_on' => '1', 'login_default_pw_on' => '1', 'otp_on' => '1', 'otp_staff_on' => '1', 'otp_fail_open' => '1', 'whatsapp_enabled' => '0', 'forgot_office_on' => '1', 'company_cin' => 'U52291GJ2026PTC174029', 'login_one_door_on' => '1', 'login_pick_pin_on' => '0']);
    $mk = static function (string $u, string $n, string $r, string $ph, string $pw, int $def) use (&$ids): int { Database::run('DELETE FROM admins WHERE username = :u OR phone = :p', ['u' => $u, 'p' => $ph]);
        $i = (int) Database::insert('admins', ['username' => $u, 'full_name' => $n, 'role' => $r, 'phone' => $ph, 'password_hash' => Security::hashPassword($pw), 'is_active' => 1, 'must_change_pw' => 0, 'pw_is_default' => $def]); Database::run("INSERT INTO admin_profiles (admin_id, country_code) VALUES ($i, '+91') ON DUPLICATE KEY UPDATE country_code = '+91'"); return $ids[] = $i; };
    $own = $mk('lgown', 'Lgown Testcounter', 'counter', '9100055501', 'Kancha-771', 0);
    $def = $mk('lgdef', 'Lgdef Testmanager', 'manager', '9100055502', 'whatever-9', 1);
    $non = $mk('lgnon', 'Lgnon Testagent', 'agent', '9100055503', 'Lgnon@2026', 0); Database::run('UPDATE admins SET phone = NULL WHERE id = :i', ['i' => $non]);
    $bos = $mk('lgbos', 'Lgbos Testowner', 'superadmin', '9100055504', 'Malik-9182', 0);

    $p = new Lg(); $h = $p->go('/admin/login.php');
    check('the page asks a name and a password, no code, no "contact the office"', str_contains($h, 'name="euser"') && str_contains($h, 'name="epass"') && substr_count($h, 'type="radio"') === 0 && !preg_match('/कार्यालय|अफिस|OTP|सम्पर्क/u', strip_tags(preg_replace('~<(script|style).*?</\1>~s', '', $h))));
    check('...and has Forgot password', str_contains($h, 'step=forgot'));
    $p->sign('lgown', 'wrong-one'); check('a wrong password stays out', !$p->in() && str_contains($p->html, 'role="alert"'));
    $p->sign('lgown', 'Kancha-771'); check('username + own password: in at once (no code can be sent)', $p->in(), $p->url);
    $q = new Lg(); $q->sign('9100055501', 'Kancha-771'); if (!$q->in()) { $q->form('held_skip'); } check('mobile + password too', $q->in(), $q->url);
    $q = new Lg(); $q->sign('Lgown Testcounter', 'Kancha-771'); if (!$q->in()) { $q->form('held_skip'); } check('the full name too', $q->in(), $q->url);
    $q = new Lg(); $q->sign('lgbos', 'Malik-9182'); check('the admin: the same, no code', $q->in(), $q->url);

    /* the code can be sent: the step has Skip */
    $set(['otp_fail_open' => '0']); $clean();
    $q = new Lg(); $q->sign('lgown', 'Kancha-771'); check('a code step: held, with Skip and WhatsApp', !$q->in() && str_contains($q->html, 'held_skip') && str_contains($q->html, 'held_hi'), $q->url);
    $q->form('held_skip'); check('Skip opens it', $q->in(), $q->url . strip_tags($q->html));
    $set(['otp_fail_open' => '1']); $clean();

    /* a password anyone can guess */
    $q = new Lg(); $q->sign('lgdef', 'Lgdef@2026'); check('Name@2026 on a new device: held, no Skip', !$q->in() && !str_contains($q->html, 'held_skip') && str_contains($q->html, 'held_hi'), $q->url);
    $q->form('held_hi', []); check('"hi" gives the WhatsApp link', str_contains($q->html, 'wa.me/') && str_contains($q->html, 'held_hi_done'));
    $bad = $q->html; $q->form('held_hi_done'); check('without the message nothing opens', !$q->in());
    $hi('login', '919999999999'); $q->form('held_hi_done'); check("another person's WhatsApp does not open it", !$q->in());
    $hi('login', '919100055502'); $q->form('held_hi_done'); check("the person's own WhatsApp opens it", $q->in(), $q->url . strip_tags($q->html));
    $q2 = new Lg(); $q2->go('/admin/login.php'); $s = new Lg(); $s->sign('lgdef', 'Lgdef@2026'); $s->go('/admin/login.php', ['mode' => 'held_skip', 'csrf' => 'x']); check('a forged Skip does not open it', !$s->in());
    copy($q->jar, $q2->jar); $q2->go('/admin/logout.php'); $clean(); $q2->sign('lgdef', 'Lgdef@2026'); check('the same browser next time: no question', $q2->in(), $q2->url);
    $q = new Lg(); $q->sign('lgnon', 'Lgnon@2026'); check('guessable and no number on file: stays out', !$q->in(), $q->url);
    $tk = new Lg(); $csrf = (string) (json_decode($tk->go('/api/csrf.php'), true)['data']['csrf'] ?? ''); $r = json_decode($tk->go('/api/pos-door.php', ['id' => 'lgdef', 'password' => 'Lgdef@2026'], true, $csrf), true); check('the ticket app does not say "in" while it is held', ($r['ok'] ?? null) === false && !$tk->in(), json_encode($r));

    Database::update('admins', ['password_hash' => Security::hashPassword('Aafnai-44x'), 'pw_is_default' => 1], 'id = :i', ['i' => $def]); $clean(); $q = new Lg(); $q->sign('lgdef', 'Aafnai-44x'); if (!$q->in()) { $q->form('held_skip'); } check('own password while the default still works: not stopped', $q->in(), $q->url);

    /* forgot */
    $clean(); $f = new Lg(); $h = $f->go('/admin/login.php?step=forgot'); check('forgot asks the CIN and the mobile', str_contains($h, 'name="cin"') && str_contains($h, 'name="who"'));
    $f->form('forgot_hi_first', ['cin' => 'U00000XX0000XXX000000', 'who' => '9100055504', 'cc' => '91']); check('a wrong CIN stops there', str_contains($f->html, 'CIN नम्बर मिलेन') && !str_contains($f->html, 'wa.me/'));
    $f->form('forgot_hi_first', ['cin' => 'u52291 gj2026ptc174029', 'who' => '9100055504', 'cc' => '91']); check('the right CIN, small letters and space: the WhatsApp link', str_contains($f->html, 'wa.me/'), strip_tags($f->html));
    $f->form('forgot_prove'); check('CIN alone changes nothing', !str_contains($f->html, 'name="pw2"'));
    $hi('reset', '919100055504'); $f->form('forgot_prove'); check('own WhatsApp confirmed: a new password', str_contains($f->html, 'name="pw2"'), strip_tags($f->html));
    $f->form('forgot_set', ['pw' => 'Naya-malik-55', 'pw2' => 'Naya-malik-55']); check('saved, and in', $f->in(), $f->url . strip_tags($f->html));
    $q = new Lg(); $q->sign('lgbos', 'Malik-9182'); check('the old password is dead', !$q->in()); $q->sign('lgbos', 'Naya-malik-55'); check('the new one opens', $q->in(), $q->url);
    $set(['forgot_office_on' => '0']); $clean(); $f = new Lg(); $f->go('/admin/login.php?step=forgot'); $f->form('forgot_hi_first', ['cin' => 'U52291GJ2026PTC174029', 'who' => '9100055504', 'cc' => '91']); $hi('reset', '919100055504'); $f->form('forgot_prove'); check('switch off: the office is not reset by WhatsApp', !str_contains($f->html, 'name="pw2"'));

    $d = (new Lg())->go('/admin/login.php?as=driver'); check('drivers keep their door', str_contains($d, 'name="emode" value="driver"'));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
foreach ($ids as $i) { Database::run('DELETE FROM admin_profiles WHERE admin_id = :i', ['i' => $i]); Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]); }
Database::run("DELETE FROM settings WHERE skey IN ('" . implode("','", $keys) . "')"); foreach ($was as $w) { Database::insert('settings', $w); } $clean();
echo "\n$pass ok, $fail failed\n"; exit($fail ? 1 : 0);
