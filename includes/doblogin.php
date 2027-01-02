<?php
/**
 * includes/doblogin.php - sign in with a name, the mobile number and the date of birth (li1, 2 Jan 2027).
 *
 * Owner: "mode छान्ने, नाम छान्ने, mobile number र date of birth हाल्ने। Password, PIN, OTP छैन।"
 *
 * One rule for the web page (admin/_dob-door.php) and the ticket POS (api/pos-door.php), so Windows and Android too.
 * Number = admins.phone, date = ap_members.dob; both are written by the office (CodeLogin::officeSetDetails). A person
 * without both is simply not in the list: the older doors (PIN, password) keep working and are one tap away.
 *
 * Both facts can be known to others, so:
 *   - OFF until the owner switches it on (login_dob_on, default 0)
 *   - 5 wrong tries on a person: wait 15 minutes. 15 wrong tries a day from browsers that person never used: only the
 *     older doors open it until tomorrow. 30 tries in 10 minutes from one address.
 *   - a pause and every first sign-in from a new device go to the admin's bell
 *   - a superadmin is asked their PIN as well while login_dob_super_pin_on = 1 (the default)
 *   - a new device signs the person's other devices out (login_dob_one_device_on, default 1)
 * The list gives a name and a counter, never a number or a date; the answer to a wrong try never says which one was wrong.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/easylogin.php';
require_once __DIR__ . '/quickunlock.php';
require_once __DIR__ . '/loginlog.php';
require_once __DIR__ . '/adminsessions.php';
require_once __DIR__ . '/adminalerts.php';
require_once __DIR__ . '/agentwallet.php';

final class DobLogin
{
    public const MODES = ['admin', 'counter', 'agent'];
    public const NO    = 'मोबाइल नम्बर वा जन्म मिति मिलेन · Mobile number or date of birth did not match.';
    private const TRIES = 5;
    private const SEC   = 900;
    private const DAY_TRIES = 15;

    public static function on(): bool
    {
        return Settings::getBool('login_dob_on', false);
    }

    public static function superPin(): bool
    {
        return Settings::getBool('login_dob_super_pin_on', true);
    }

    public static function modeOf(string $role): string
    {
        return in_array($role, ['counter', 'agent'], true) ? $role : ($role === 'viewer' ? '' : 'admin');
    }

    /** Ten digits of the number on file; '' when it is no mobile. */
    private static function ten(string $s): string
    {
        $d = preg_replace('/\D/', '', $s) ?? '';
        return strlen($d) >= 10 ? substr($d, -10) : '';
    }

    /** Every open account with what it still lacks. For the admin page only: it never carries the number or the date. @return list<array<string,mixed>> */
    public static function everyone(): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT a.id, a.full_name, a.username, a.role, a.phone, m.dob, (COALESCE(a.pin_hash, '') <> '') AS pin, p.counter_code, p.counter_name
               FROM admins a LEFT JOIN ap_members m ON m.admin_id = a.id LEFT JOIN admin_profiles p ON p.admin_id = a.id
              WHERE a.is_active = 1 ORDER BY a.full_name, a.id") as $r) {
            $mode = self::modeOf((string) $r['role']);
            if ($mode === '') { continue; }
            $out[] = ['id' => (int) $r['id'], 'name' => trim((string) $r['full_name']) ?: (string) $r['username'], 'role' => (string) $r['role'], 'mode' => $mode,
                'desk' => (string) ($r['counter_code'] ?? ''), 'place' => trim((string) ($r['counter_name'] ?? '')), 'phone' => self::ten((string) $r['phone']) !== '', 'dob' => (string) ($r['dob'] ?? '') !== '', 'pin' => (int) $r['pin'] === 1];
        }
        return $out;
    }

    /** May this row of everyone() use the door? */
    public static function complete(array $p): bool
    {
        return $p['phone'] && $p['dob'] && ($p['role'] !== 'superadmin' || !self::superPin() || $p['pin']);
    }

    /** The names a mode shows. Two people with one name are told apart by their counter. @return list<array{id:int,name:string,sub:string,pin:bool}> */
    public static function people(string $mode): array
    {
        $out = [];
        foreach (self::on() ? self::everyone() : [] as $p) {
            if ($p['mode'] === $mode && self::complete($p)) {
                $out[] = ['id' => $p['id'], 'name' => self::short($p['name']), 'sub' => $p['place'], 'pin' => $p['role'] === 'superadmin' && self::superPin()];
            }
        }
        /* two entries that would read the same: these show the whole name, and the account's code if that is the same too */
        $n = array_count_values(array_map(static fn(array $x): string => $x['name'] . '|' . $x['sub'], $out));
        foreach ($out as $i => $x) { if ($n[$x['name'] . '|' . $x['sub']] > 1) { $out[$i]['name'] = (string) Database::scalar('SELECT full_name FROM admins WHERE id = :i', ['i' => $x['id']], $x['name']); } }
        $n = array_count_values(array_map(static fn(array $x): string => $x['name'] . '|' . $x['sub'], $out));
        foreach ($out as $i => $x) { if ($n[$x['name'] . '|' . $x['sub']] > 1) { $out[$i]['sub'] = trim($x['sub'] . ' · ' . (AgentWallet::agentCodeLabel($x['id']) ?: 'ID ' . $x['id']), ' ·'); } }
        return $out;
    }

    /** The public page shows a short name only: "Ram Bahadur Thapa" -> "Ram T." */
    private static function short(string $n): string
    {
        $w = preg_split('/\s+/u', trim($n)) ?: [];
        return count($w) < 2 ? trim($n) : $w[0] . ' ' . mb_substr((string) end($w), 0, 1) . '.';
    }

    /** Day, month and year as typed (either order of the boxes is the page's business). '' = no such date. */
    public static function date(mixed $d, mixed $m, mixed $y): string
    {
        foreach ([$d, $m, $y] as $v) {
            if (!is_scalar($v) || preg_match('/^\d{1,4}$/', trim((string) $v)) !== 1) { return ''; }
        }
        [$d, $m, $y] = [(int) $d, (int) $m, (int) $y];
        return $y >= 1900 && checkdate($m, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : '';
    }

    /** @return array{ok:bool, error?:string, redirect?:string, desk?:string} */
    public static function attempt(string $mode, int $id, string $mobile, string $dob, string $pin = ''): array
    {
        if (!self::on() || !in_array($mode, self::MODES, true)) {
            return ['ok' => false, 'error' => 'यो तरिका बन्द छ — PIN वा पासवर्डले खोल्नुहोस् · Use your PIN or password.'];
        }
        if (!Security::rateLimit('easy_login_ip', Security::clientIp(), 30, 600, 600)) {
            return ['ok' => false, 'error' => 'धेरै पटक प्रयास भयो — १० मिनेटपछि · Too many tries, wait 10 minutes.'];
        }
        $no = ['ok' => false, 'error' => self::NO];
        if (array_filter(self::people($mode), static fn(array $p): bool => $p['id'] === $id) === []) {
            return $no;
        }
        $a     = (array) Database::fetch('SELECT * FROM admins WHERE id = :i AND is_active = 1', ['i' => $id]);
        $known = self::usedHere($id);
        $key   = ($known ? 'k:' : 'd:') . $id;      // a stranger's wrong tries never pause the person's own device
        $wait  = ['ok' => false, 'error' => '५ पटक मिलेन — १५ मिनेटपछि फेरि गर्नुहोस् · 5 wrong tries, wait 15 minutes.'];
        if (!EasyLogin::precount($key, 'dob_login', self::TRIES, self::SEC, self::SEC)) {
            return $wait;
        }
        if (!$known && !EasyLogin::precount($key, 'dob_login_day', self::DAY_TRIES, 86400, 86400)) {
            return ['ok' => false, 'error' => 'आज धेरै पटक मिलेन — PIN वा पासवर्डले खोल्नुहोस्, वा एडमिनलाई भन्नुहोस् · Too many wrong tries today: use your PIN or password, or ask the admin.'];
        }
        $want  = (string) Database::scalar('SELECT dob FROM ap_members WHERE admin_id = :i', ['i' => $id], '');
        $ten   = self::ten((string) ($a['phone'] ?? ''));
        $right = (int) hash_equals($ten, self::ten($mobile)) & (int) hash_equals($want, $dob) & (int) ($ten !== '' && $want !== '');
        if ($right === 1 && (string) $a['role'] === 'superadmin' && self::superPin()) {
            $right = preg_match('/^\d{4,6}$/', $pin) === 1 && !empty(QuickUnlock::match([$id], 'pin', $pin)['ok']) ? 1 : 0;
        } elseif ((string) $a['role'] === 'superadmin' && self::superPin()) {
            password_verify($pin, (string) ($a['pin_hash'] ?? ''));      // the same work, so the time taken does not tell that the number and the date were right
        }
        if ($right !== 1) {
            LoginLog::record((string) $a['username'], 'bad_password', $id, 'dob');
            if (!EasyLogin::failed($key, 'dob_login', self::TRIES, self::SEC)) {
                AdminAlerts::push('login_paused', 'लगइन रोकियो · Sign-in paused', self::label($a) . ' — ५ पटक मिलेन, १५ मिनेट रोकियो। ' . self::device(), '/admin/sessions.php', '🔒', 'dobwait:' . $id . ':' . (int) floor(time() / self::SEC));
                return $wait;
            }
            return (string) $a['role'] === 'superadmin' && self::superPin() ? ['ok' => false, 'error' => 'मोबाइल, जन्म मिति वा PIN मिलेन · Mobile, date of birth or PIN did not match.'] : $no;
        }
        EasyLogin::refund($key, 'dob_login');
        if (!$known) { EasyLogin::refund($key, 'dob_login_day'); }

        if ((string) ($a['password_hash'] ?? '') === '') {      // Auth::openAfterQuick needs one on file; nobody knows this one
            $a['password_hash'] = Security::hashPassword(bin2hex(random_bytes(16)));
            Database::update('admins', ['password_hash' => $a['password_hash']], 'id = :i', ['i' => $id]);
        }
        if ((int) ($a['must_change_pw'] ?? 0) === 1 && (string) $a['role'] !== 'superadmin') {      // never forced at this door, as at the password and PIN doors
            Database::run('UPDATE admins SET must_change_pw = 0 WHERE id = :i', ['i' => $id]);
            $a['must_change_pw'] = 0;
        }
        try {
            $r = Auth::openAfterQuick($a, 'dob');
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if (!empty($r['twofa']) || !empty($r['devices'])) {     // only an account that switched its own 2-step code on
            return ['ok' => true, 'redirect' => '/admin/login.php?step=' . (!empty($r['twofa']) ? 'admin_otp' : 'devices')];
        }
        $s = $_SESSION[ADMIN_SESSION_KEY] ?? [];
        $_SESSION[ADMIN_SESSION_KEY]['qk_ok'] = true;           // no PIN set-up page after this door
        $out = Settings::getBool('login_dob_one_device_on', true) ? AdminSessions::endOthers($id, (string) ($s['sk'] ?? ''), 'signed in on a new device') : 0;
        if (!$known) {
            AdminAlerts::push('login_new_device', 'नयाँ उपकरणबाट लगइन · New device', self::label($a) . ' — ' . self::device() . ($out > 0 ? ' पुरानो उपकरण बन्द भयो।' : ''), '/admin/sessions.php', '📱', 'dobdev:' . $id . ':' . substr(LoginLog::deviceHash(), 0, 16) . ':' . date('Ymd'));
        }
        QuickUnlock::rememberDevice($id);
        return ['ok' => true, 'redirect' => Auth::homeUrl($a), 'desk' => (string) Database::scalar('SELECT counter_code FROM admin_profiles WHERE admin_id = :i', ['i' => $id], '')];
    }

    /** Has this account signed in on this browser before? (the device cookie, never what the visitor says) */
    private static function usedHere(int $id): bool
    {
        $h = LoginLog::deviceHash();
        return $h !== '' && Database::exists("SELECT 1 FROM admin_login_events WHERE admin_id = :i AND device_hash = :h AND outcome = 'success'", ['i' => $id, 'h' => $h]);
    }

    private static function label(array $a): string
    {
        return (trim((string) ($a['full_name'] ?? '')) ?: (string) ($a['username'] ?? '')) . ' (' . (string) ($a['role'] ?? '') . ')';
    }

    private static function device(): string
    {
        return LoginLog::deviceLabel((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) . ', ' . date('d M, h:i A') . '.';
    }

    /** The office writes a number and a date; a superadmin may write their own. */
    public static function save(int $id, string $dob, string $mobile, string $cc, int $by): array
    {
        require_once __DIR__ . '/codelogin.php';
        $ten = self::ten($mobile);      // one person, one registered number
        $who = $ten === '' ? null : Database::fetch("SELECT full_name, username FROM admins WHERE is_active = 1 AND id <> :i AND RIGHT(REPLACE(REPLACE(COALESCE(phone, ''), ' ', ''), '-', ''), 10) = :p LIMIT 1", ['i' => $id, 'p' => $ten]);
        if ($who !== null) {
            return ['ok' => false, 'error' => 'यो नम्बर ' . ($who['full_name'] ?: $who['username']) . ' को नाममा छ · That number belongs to someone else.'];
        }
        if ($id !== $by) {
            return CodeLogin::officeSetDetails($id, $dob, $mobile, $cc, $by, true);
        }
        if (self::ten($mobile) === '' || !Security::isValidDate($dob) || $dob >= date('Y-m-d') || $dob < '1930-01-01') {
            return ['ok' => false, 'error' => 'सही मोबाइल र जन्म मिति लेख्नुहोस् · Enter a valid mobile and date of birth.'];
        }
        require_once __DIR__ . '/agentpro.php';
        AgentPro::saveCard($id, ['dob' => $dob], $by);
        Database::update('admins', ['phone' => self::ten($mobile)], 'id = :i', ['i' => $id]);
        Database::run('INSERT INTO admin_profiles (admin_id, country_code) VALUES (:a, :c) ON DUPLICATE KEY UPDATE country_code = VALUES(country_code)', ['a' => $id, 'c' => $cc === '977' ? '977' : '91']);
        Logger::audit('admin.login.details_set', 'admin', (string) $id, null, ['mobile' => maskPhone(self::ten($mobile)), 'dob' => 'set'], 'own number and date of birth set');
        return ['ok' => true];
    }

    /** Why the switch may not go on yet ('' = it may): the person switching it must be able to come back in. */
    public static function notReady(int $me): string
    {
        foreach (self::everyone() as $p) {
            if ($p['id'] === $me) {
                return self::complete($p) ? '' : 'पहिले आफ्नै मोबाइल, जन्म मिति' . ($p['role'] === 'superadmin' && self::superPin() ? ' र PIN' : '') . ' राख्नुहोस् · Set your own details first.';
            }
        }
        return 'Account not found.';
    }
}
