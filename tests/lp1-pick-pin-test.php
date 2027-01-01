<?php
/** lp1-pick-pin-test.php (1 Jan 2027) - choose Admin / Counter / Agent, then only the PIN; whose ticket it is. Test databases only; needs --http=URL on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['quickunlock', 'easylogin', 'deskpin', 'soldvia', 'ticket'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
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
$keys = ['login_password_free_on', 'login_easy_on', 'otp_on', 'otp_staff_on', 'login_one_door_on', 'login_people_pin_on', 'login_pick_pin_on', 'quick_unlock_on', 'staff_signout_hidden_on', 'company_agent_code', 'portal_login_on'];
$in = "'" . implode("','", $keys) . "'";
$was = Database::fetchAll("SELECT * FROM settings WHERE skey IN ($in)");
$set = static function (array $s): void { foreach ($s as $k => $v) { Settings::set($k, $v, 'string', 'security'); } Settings::flush(); };
$clean = static function (): void { Database::run("DELETE FROM rate_limits WHERE bucket REGEXP 'easy|quick|one_door|login|otp|pick|pos'"); Database::run('UPDATE admins SET unlock_failed = 0, unlock_locked_until = NULL, unlock_strikes = 0'); };
$ids = []; $oldSupers = array_column(Database::fetchAll("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1"), 'id');
$csrf = static function (string $h): array { preg_match('/name="([^"]*csrf[^"]*)" value="([^"]*)"/i', $h, $m); return isset($m[1]) ? [$m[1] => $m[2]] : []; };
try {
    $clean(); $set(['login_password_free_on' => '0', 'login_easy_on' => '1', 'otp_on' => '0', 'otp_staff_on' => '0', 'login_one_door_on' => '1', 'login_people_pin_on' => '1', 'login_pick_pin_on' => '1', 'quick_unlock_on' => '1', 'staff_signout_hidden_on' => '0', 'portal_login_on' => '0']);
    if ($oldSupers !== []) { Database::run('UPDATE admins SET is_active = 0 WHERE id IN (' . implode(',', array_map('intval', $oldSupers)) . ')'); }
    $mk = static function (string $u, string $n, string $r, string $pw, string $pin, string $ph = '', int $must = 0) use (&$ids): int { Database::run('DELETE FROM admins WHERE username = :u', ['u' => $u]);
        $i = (int) Database::insert('admins', ['username' => $u, 'full_name' => $n, 'role' => $r, 'phone' => $ph !== '' ? $ph : null, 'password_hash' => Security::hashPassword($pw), 'is_active' => 1, 'must_change_pw' => $must, 'pw_is_default' => 0]); if ($pin !== '') { QuickUnlock::set($i, 'pin', $pin); } return $ids[] = $i; };
    $boss = $mk('lpboss', 'Lpboss Owner', 'superadmin', 'Malik-9182', '7391');
    $ag   = $mk('lpagent', 'Lpagent One', 'agent', 'Agent-9182', '4826', '9000012345', 1);
    $ag2  = $mk('lpagent2', 'Lpagent Two', 'agent', 'Agent-9182', '', '9000012346');
    $desk = (string) array_key_first(CounterDesk::all(true));
    $had  = DeskPin::clerk($desk);
    $r    = DeskPin::set($desk, '5927', $boss); $clerk = (int) DeskPin::clerk($desk)['id'];

    /* ---- the page ---- */
    $n = new Br(); $h = $n->go('/admin/login.php');
    check('a new browser: three buttons, no box, no name', substr_count($h, 'pick=') === 3 && !str_contains($h, 'id="ef"') && !str_contains($h, 'Lpboss') && !str_contains($h, 'Lpagent'), strip_tags($h));
    $h = $n->go('/admin/login.php?pw=1'); check('the password form is one tap away', str_contains($h, 'name="epass"') && str_contains($h, 'name="euser"'));

    foreach (['agent', 'admin'] as $pp) { $h = $n->go('/admin/login.php?portal=' . $pp); check('the link for the ' . $pp . ' goes straight to that PIN', str_contains($n->url, 'pick=' . $pp) && str_contains($h, 'name="epin"'), $n->url); }

    /* ---- admin ---- */
    $h = $n->go('/admin/login.php?pick=admin'); check('Admin: only the PIN, four long, and not whose it is', str_contains($h, 'name="epin"') && str_contains($h, 'data-len="4"') && !str_contains($h, 'name="epass"') && !str_contains($h, 'type="text"') && !str_contains($h, 'Lpboss'));
    $n->send(['epin' => '7391'], '/admin/login.php?pick=admin'); check('Admin + PIN opens on a new browser', $n->in(), $n->url . strip_tags($n->html)); $n->out();
    $h = $n->go('/admin/login.php'); check('next time here: the name is there and only the PIN is asked', str_contains($h, 'Lpboss Owner') && str_contains($h, 'name="epin"'));
    $h = $n->go('/admin/login.php?who=new'); check('someone else: the three buttons', substr_count($h, 'pick=') === 3);

    $x = new Br(); for ($i = 0; $i < 4; $i++) { $x->send(['epin' => '1' . $i . '93'], '/admin/login.php?pick=admin'); }
    check('four wrong tries: out', !$x->in());
    $x->send(['epin' => '7391'], '/admin/login.php?pick=admin'); check('the fifth is refused even when right', !$x->in() && str_contains($x->html, 'use your password'), strip_tags($x->html));
    $y = new Br(); $y->send(['epin' => '7391'], '/admin/login.php?pick=admin'); check('...from any other new browser too', !$y->in());
    $y->go('/admin/login.php?step=c_code'); $y->go('/admin/login.php', ['mode' => 'c_code', 'code' => 'lpboss'] + $csrf($y->html)); $y->go('/admin/login.php', ['mode' => 'c_unlock', 'qk_kind' => 'pin', 'qk_val' => '7391'] + $csrf($y->html)); check('...and the older code door is no way round it', !$y->in(), $y->url);
    $n->send(['epin' => '7391']); check("the admin's own browser still opens with the PIN", $n->in(), strip_tags($n->html)); $n->out();
    $y->send(['euser' => 'lpboss', 'epass' => 'Malik-9182'], '/admin/login.php?pw=1'); check('the password still opens', $y->in(), $y->url); $y->out(); $clean();
    Database::run('UPDATE admins SET pin_hash = NULL WHERE id = :i', ['i' => $boss]); $z = new Br(); $z->send(['epin' => '7391'], '/admin/login.php?pick=admin'); check('an admin without a PIN: no way in', !$z->in()); QuickUnlock::set($boss, 'pin', '7391'); $clean();

    /* ---- counter ---- */
    $c = new Br(); $h = $c->go('/admin/login.php?pick=counter'); check('Counter: the ones with a PIN to tap', str_contains($h, 'c=' . $desk) && !str_contains($h, 'name="epin"'));
    $c->send(['epin' => '5927'], '/admin/login.php?pick=counter&c=' . $desk); check('Counter + PIN opens', $c->in(), $c->url . strip_tags($c->html)); $c->out(); $clean();
    $c2 = new Br(); $c2->send(['epin' => '7391'], '/admin/login.php?pick=counter&c=' . $desk); check("the admin's PIN does not open a counter", !$c2->in());
    $h = $c2->go('/admin/login.php?pick=counter&c=NOPE'); check('an unknown counter: the list again', str_contains($h, 'c=' . $desk) && !str_contains($h, 'name="epin"')); $clean();

    /* ---- agent ---- */
    $a = new Br(); $a->send(['ewho' => '9000012345', 'epin' => '4826'], '/admin/login.php?pick=agent'); check('Agent: mobile + PIN opens, no forced password page', $a->in() && !str_contains($a->url, 'change-password'), $a->url . strip_tags($a->html)); $a->out(); $clean();
    $a = new Br(); $a->send(['ewho' => '+91 90000 12345', 'epin' => '4826'], '/admin/login.php?pick=agent'); check('the mobile with +91 and spaces', $a->in(), $a->url); $a->out(); $clean();
    $a = new Br(); $a->send(['ewho' => '9000012345', 'epin' => '1111'], '/admin/login.php?pick=agent'); $w1 = strip_tags((string) strstr($a->html, 'role="alert"')); check('a wrong PIN stays, the number kept', !$a->in() && str_contains($a->html, 'value="9000012345"'));
    $a->send(['ewho' => '9000012346', 'epin' => '4826'], '/admin/login.php?pick=agent'); $w2 = (string) strstr($a->html, 'role="alert"'); $a->send(['ewho' => '9111111111', 'epin' => '4826'], '/admin/login.php?pick=agent'); $w3 = (string) strstr($a->html, 'role="alert"');
    check('no PIN set and an unknown number read the same', !$a->in() && strtok($w2, '<') === strtok($w3, '<'), strtok($w2, '<') . '|' . strtok($w3, '<')); $clean();
    for ($i = 0; $i < 5; $i++) { $a->send(['ewho' => '9000012345', 'epin' => '90' . $i . '7'], '/admin/login.php?pick=agent'); } $a->send(['ewho' => '9000012345', 'epin' => '4826'], '/admin/login.php?pick=agent'); check('five wrong: the right one waits', !$a->in()); $clean();
    $a->send(['ewho' => '9000012345', 'epin' => '4826'], '/admin/login.php?pick=agent&next=change-password.php'); check('a deep link still wins', $a->in() && str_contains($a->url, 'change-password'), $a->url); $a->out();
    $a->go('/admin/login.php', ['door' => 'easy', 'epick' => 'agent', 'ewho' => '9000012345', 'epin' => '4826']); check('without the page token: refused', !$a->in()); $clean();
    $set(['login_pick_pin_on' => '0']); $o = new Br(); $h = $o->go('/admin/login.php'); check('switch off: the old page', !str_contains($h, 'pick=') && str_contains($h, 'name="epass"')); $set(['login_pick_pin_on' => '1']);
    $h = (new Br())->go('/admin/login.php?as=driver'); check('drivers keep their door', str_contains($h, 'name="emode" value="driver"') && str_contains($h, 'name="epass"'));

    /* ---- the PIN page ---- */
    $b = new Br(); $b->send(['epin' => '7391'], '/admin/login.php?pick=admin'); $h = $b->go('/admin/counter-pins.php'); check('the PIN page lists counters and people', str_contains($h, 'desk[' . $desk . ']') && str_contains($h, 'who[' . $ag2 . ']') && !str_contains($h, 'who[' . $boss . ']'), $b->url);
    $b->go('/admin/counter-pins.php', ['who' => [$ag2 => '3864', $ag => '1234', $boss => '8462']] + $csrf($h)); check('a good PIN is saved and shown once, an easy one refused', str_contains($b->html, '3864') && str_contains($b->html, 'Lpagent Two') && str_contains($b->html, 'role="alert"'), strip_tags($b->html));
    check("the admin's own PIN is not changed there", QuickUnlock::match([$boss], 'pin', '7391')['ok']);
    $b->go('/admin/counter-pins.php'); check('not shown again', !str_contains($b->html, '3864')); $clean();
    $a->send(['ewho' => '9000012346', 'epin' => '3864'], '/admin/login.php?pick=agent'); check('the new PIN opens', $a->in(), $a->url); $a->go('/admin/counter-pins.php'); check('an agent cannot open the PIN page', !str_contains($a->html, 'name="who[')); $a->out(); $clean();

    /* ---- whose ticket ---- */
    $set(['company_agent_code' => 'SHG-9901']);
    $co = SoldVia::companyId();
    $rows = [['agent', ['sold_by_admin_id' => $ag, 'source' => 'admin']], ['agent', ['sold_by_admin_id' => $ag, 'source' => 'web']], ['company', ['sold_by_admin_id' => $clerk, 'source' => 'counter']], ['company', ['sold_by_admin_id' => $boss, 'source' => 'counter']],
        ['company', ['sold_by_admin_id' => 0, 'source' => 'counter']], ['individual', ['sold_by_admin_id' => 0, 'source' => 'web']], ['company', ['sold_by_admin_id' => 0, 'source' => 'web', 'booked_by_admin_id' => $clerk]], ['agent', ['sold_by_admin_id' => $clerk, 'sub_agent_admin_id' => $ag, 'source' => 'agent']]];
    foreach ($rows as [$want, $row]) { check('whose: ' . $want . ' ' . json_encode($row), SoldVia::kind($row) === $want, SoldVia::kind($row)); }
    $bad = 0; $seen = [];
    foreach (Database::fetchAll('SELECT b.*, a.role AS agent_role, ' . SoldVia::sql() . ' AS via FROM bookings b LEFT JOIN admins a ON a.id = b.sold_by_admin_id') as $row) { $k = SoldVia::kind($row); $seen[$k] = ($seen[$k] ?? 0) + 1; $bad += $k === $row['via'] ? 0 : 1; }
    check('the query says the same as the rule for every booking here', $bad === 0 && $seen !== [], json_encode($seen));
    foreach (['/admin/bookings.php?via=agent', '/admin/bookings.php?via=individual', '/admin/ticket-statement.php?range=custom&from=2026-01-01&to=2027-01-01', '/admin/ticket-statement.php?view=counter', '/admin/counter-pins.php', '/api/pos-report.php?from=2026-12-01&to=2027-01-01'] as $p) {
        if (!$b->in()) { $b->send(['epin' => '7391'], '/admin/login.php?pick=admin'); }
        $h = $b->go($p); check('opens: ' . $p, !preg_match('/Fatal error|<b>Warning|SQLSTATE/', $h) && strlen($h) > 300 && !str_contains($b->url, 'login.php'), $b->url . ' ' . strip_tags($h));
    }
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
if ($oldSupers !== []) { Database::run('UPDATE admins SET is_active = 1 WHERE id IN (' . implode(',', array_map('intval', $oldSupers)) . ')'); }
if (isset($clerk)) { if (($had['id'] ?? 0) == $clerk) { Database::run('UPDATE admins SET pin_hash = :h WHERE id = :i', ['h' => $had['pin_hash'] ?? null, 'i' => $clerk]); } else { $ids[] = $clerk; } }
foreach ($ids as $i) { Database::run('DELETE FROM admin_profiles WHERE admin_id = :i', ['i' => $i]); Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]); }
Database::run("DELETE FROM settings WHERE skey IN ($in)"); foreach ($was as $w) { Database::insert('settings', $w); } $clean();
echo "\n$pass ok, $fail failed\n"; exit($fail ? 1 : 0);
