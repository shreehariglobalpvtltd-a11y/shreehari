<?php
/**
 * =====================================================================
 *  CounterPortal - one simple door per counter (25 Dec 2026).
 *
 *  Owner: "login system ni android wala hatdeu, euta simple portal, admin le set gardine
 *  mobile number ra password, no otp for agent; rajkot, amd, surat, mehsana, nepalgunj ko
 *  lagi specific login portal".
 *
 *    /counter              pick your counter (the browser remembers it)
 *    /counter/<slug>       rajkot | ahmedabad | surat | mehsana | nepalgunj: mobile + password
 *    /counter/agent        a seller with no counter of their own
 *
 *  Who: agent, counter, scanner (ROLES). The office (superadmin, manager, official, accountant)
 *  never opens here - it keeps /admin/login.php with its WhatsApp code / 2FA.
 *
 *  What replaces the WhatsApp code on a new device, which this door skips for ROLES:
 *    - only a password the office (or the person) really set opens it: the guessable
 *      FirstName@2026 is refused here, always;
 *    - 5 wrong tries on an account = 15 minutes' wait (EasyLogin's lock, shared by every door),
 *      30 tries per IP in 10 minutes, every try audited;
 *    - the account must belong to THIS counter (admin_profiles.counter_code);
 *    - a first sign-in from a new device rings the office bell (AdminAlerts).
 *
 *  Switches (settings, group 'login'): portal_login_on (master, default OFF), portal_no_otp_on,
 *  portal_no_pin_on (no PIN / pattern set-up, idle lock or relock for ROLES), portal_desks.
 *  Master off = every old door exactly as before.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CounterPortal
{
    public const ROLES         = ['agent', 'counter', 'scanner'];
    public const AGENT         = 'agent';      // the door of a seller with no counter
    public const COOKIE        = 'shg_door';   // which door this browser uses: a slug, or 'office'
    public const DEFAULT_DESKS = 'RJT,AMD,SRT,MSA,NPJ';
    private const OFFICE_SEC   = 1800;

    /** code => [slug, Nepali, English] - the towns the owner named; any other desk makes its own from its name. */
    private const TOWNS = [
        'RJT' => ['rajkot', 'राजकोट', 'Rajkot'],
        'AMD' => ['ahmedabad', 'अहमदाबाद', 'Ahmedabad'],
        'SRT' => ['surat', 'सुरत', 'Surat'],
        'MSA' => ['mehsana', 'मेहसाना', 'Mehsana'],
        'NPJ' => ['nepalgunj', 'नेपालगञ्ज', 'Nepalgunj'],
    ];

    public static function on(): bool
    {
        return Settings::getBool('portal_login_on', false);
    }

    /** Does this door skip the new-device WhatsApp code for this role? */
    public static function skipsOtp(string $role, mixed $extra = null): bool
    {
        return in_array($role, self::ROLES, true) && self::on() && Settings::getBool('portal_no_otp_on', true)
            && !self::hasOfficePower($role, $extra);
    }

    /** Can this account change other people's logins or the settings? Then it keeps the WhatsApp code, whatever its role is called. */
    public static function hasOfficePower(string $role, mixed $extra): bool
    {
        $extra = is_string($extra) ? json_decode($extra, true) : $extra;
        $has   = array_merge(Auth::rolePermissions($role), is_array($extra) ? array_values($extra) : []);
        return array_intersect(['staff.manage', 'staff.credentials', 'settings.manage'], $has) !== [];
    }

    /** No PIN / pattern set-up, idle lock or relock for this role? */
    public static function noPin(string $role): bool
    {
        return in_array($role, self::ROLES, true) && self::on() && Settings::getBool('portal_no_pin_on', true);
    }

    public static function noPinFor(int $adminId): bool
    {
        if ($adminId <= 0 || !self::on()) {
            return false;
        }
        return self::noPin((string) Database::scalar('SELECT role FROM admins WHERE id = :i', ['i' => $adminId], ''));
    }

    /* =================================================================
     *  The counters
     * ================================================================= */

    /**
     * The counters that have a door, in the owner's order: slug => desk. A code the office
     * switched off (or never made) has none.
     *
     * @return array<string, array{slug: string, code: string, ne: string, en: string, name: string, flag: string, country: string}>
     */
    public static function desks(): array
    {
        $out = [];
        foreach (explode(',', strtoupper(Settings::getString('portal_desks', self::DEFAULT_DESKS))) as $code) {
            $code = trim($code);
            $d    = $code !== '' ? CounterDesk::get($code) : null;
            if ($d === null || (int) ($d['is_active'] ?? 0) !== 1) {
                continue;
            }
            $name = (string) $d['name'];
            [$slug, $ne, $en] = self::TOWNS[$code] ?? self::townFromName($name, $code);
            if ($slug === '' || $slug === self::AGENT || isset($out[$slug])) {
                continue;
            }
            $country = strtoupper((string) ($d['country'] ?? 'IN')) === 'NP' ? 'NP' : 'IN';
            $out[$slug] = ['slug' => $slug, 'code' => $code, 'ne' => $ne, 'en' => $en, 'name' => $name,
                           'flag' => CounterDesk::flag($country), 'country' => $country];
        }
        return $out;
    }

    /** @return array{0: string, 1: string, 2: string} */
    private static function townFromName(string $name, string $code): array
    {
        $town = (string) (preg_split('/[^A-Za-z]+/', CounterDesk::townOf($name), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '');
        $town = $town !== '' ? ucfirst(strtolower($town)) : $code;
        return [strtolower($town), $town, $town];
    }

    /** Is this desk code served by that door? The same code, or another desk of the same town (NPJD at Nepalgunj). */
    public static function sameTown(string $code, array $desk): bool
    {
        if ($code === '') {
            return false;
        }
        return $code === $desk['code']
            || CounterDesk::deskTownMatches((string) (CounterDesk::get($code)['name'] ?? ''), (string) $desk['slug']);
    }

    /** The door of a desk code ('' = that desk has none). */
    public static function slugFor(string $code): string
    {
        foreach (self::desks() as $slug => $d) {
            if (self::sameTown($code, $d)) {
                return $slug;
            }
        }
        return '';
    }

    public static function url(string $slug = ''): string
    {
        return '/counter' . ($slug !== '' ? '/' . $slug : '');
    }

    /* =================================================================
     *  Which door a browser gets
     * ================================================================= */

    public static function rememberDoor(string $door): void
    {
        $_COOKIE[self::COOKIE] = $door;
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            setcookie(self::COOKIE, $door, ['expires' => time() + 400 * 86400, 'path' => '/',
                'secure' => Security::isHttps(), 'httponly' => true, 'samesite' => 'Lax']);
        }
    }

    /** The counter this browser last used ('' = none, or it uses the office door). */
    public static function rememberedDoor(): string
    {
        $c = (string) ($_COOKIE[self::COOKIE] ?? '');
        return $c === self::AGENT || isset(self::desks()[$c]) ? $c : '';
    }

    /**
     * Should a plain GET of admin/login.php go to /counter? Never in the middle of an office
     * sign-in (a code step, a device step, the lock screen), and never for a browser that uses
     * the office door.
     *
     * @param array<string, mixed> $get
     */
    public static function takesLogin(array $get): bool
    {
        if (!self::on() || Auth::deviceHold() !== null || Auth::newDeviceHold() || Auth::lockedSession() !== null) {
            return false;
        }
        $office = array_intersect(array_keys($get), ['office', 'classic', 'step', 'other', 'code', 'forget', 'relock', 'portal_old', 'as']) !== []
            || (string) ($get['portal'] ?? '') === 'admin';
        if ($office) {
            $_SESSION['portal_office'] = time();   // the steps that follow stay on the office door
            $chose = isset($get['office']) || (string) ($get['portal'] ?? '') === 'admin';   // a relock / code step is not a choice of door
            if ($chose && self::rememberedDoor() === '' && !isset($get['once'])) {   // once = a seller falling back to the WhatsApp code today
                self::rememberDoor('office');      // a counter's own PC keeps its counter
            }
            return false;
        }
        if ((int) ($_SESSION['portal_office'] ?? 0) > time() - self::OFFICE_SEC) {
            return false;
        }
        return (string) ($_COOKIE[self::COOKIE] ?? '') !== 'office';
    }

    /* =================================================================
     *  The door
     * ================================================================= */

    /** 10-digit mobile (+91 / +977 / 0 taken off), '' when it is not one. */
    public static function mobile10(string $raw): string
    {
        $raw = strtr(trim($raw), array_combine(
            ['०', '१', '२', '३', '४', '५', '६', '७', '८', '९'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9']
        ));
        if (preg_match('/^[+\d\s\-().]{10,24}$/', $raw) !== 1) {
            return '';
        }
        $p = normalisePhone($raw);
        return strlen($p) === 10 && !isPlaceholderPhone($p) ? $p : '';
    }

    /**
     * The country the office TYPED (+977... -> '977', +91... -> '91'), '' when it typed none. Never guessed from the
     * counter: 98XXXXXXXX exists in India and in Nepal, and a guess would send a password to a stranger's WhatsApp.
     */
    public static function typedCountry(string $raw): string
    {
        return countryDialCode(resolvePhoneCountry('', strtr($raw, array_combine(
            ['०', '१', '२', '३', '४', '५', '६', '७', '८', '९'],
            ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9']
        ))));
    }

    /** Is this the guessable FirstName@2026 of that person? */
    public static function isDefaultPassword(string $fullName, string $pw): bool
    {
        $def = EasyLogin::defaultFor($fullName);
        return $def !== '' && mb_strtolower($pw) === mb_strtolower($def);
    }

    /**
     * Mobile + password at one door.
     *
     * @return array{ok: bool, error?: string, redirect?: string, go?: string, why?: string}
     *         go = the door this account belongs to (only after its password was right); 'code' = the old WhatsApp-code door
     */
    public static function attempt(string $door, string $mobile, string $pw): array
    {
        require_once INCLUDE_PATH . '/easylogin.php';
        $desk = $door === self::AGENT ? null : (self::desks()[$door] ?? null);
        if (!self::on() || ($door !== self::AGENT && $desk === null)) {
            return ['ok' => false, 'why' => 'door', 'error' => 'यो काउन्टर खुला छैन · This counter is not open.'];
        }
        $bad    = ['ok' => false, 'why' => 'bad', 'error' => 'मोबाइल वा पासवर्ड मिलेन · Mobile or password did not match.'];
        $locked = ['ok' => false, 'why' => 'locked', 'go' => 'code', 'error' => '५ पटक गलत भयो — १५ मिनेट पर्खनुहोस्, वा अफिसलाई नयाँ पासवर्ड राख्न भन्नुहोस् · 5 wrong tries: wait 15 minutes, or ask the office for a new password.'];
        if (!Security::rateLimit('easy_login_ip', Security::clientIp(), 30, 600, 600)) {
            return ['ok' => false, 'why' => 'ip', 'error' => 'धेरै पटक प्रयास भयो — १० मिनेटपछि · Too many tries, wait 10 minutes.'];
        }
        $p10 = self::mobile10($mobile);
        if ($p10 === '') {
            return ['ok' => false, 'why' => 'mobile', 'error' => '१० अङ्कको मोबाइल नम्बर लेख्नुहोस् · Type your 10-digit mobile number.'];
        }
        if ($pw === '') {
            return ['ok' => false, 'why' => 'empty', 'error' => 'पासवर्ड लेख्नुहोस् · Type your password.'];
        }
        if (str_contains($pw, "\0")) {
            return $bad;   // bcrypt refuses a NUL: answered the same for every number
        }

        $owners = Auth::adminsByPhone($p10);
        $cands  = array_slice(array_values(array_filter($owners,
            static fn(array $r): bool => in_array((string) ($r['role'] ?? ''), self::ROLES, true))), 0, 3);
        if ($cands === []) {   // an unknown number (or an office one) looks and times exactly like a wrong password
            // an office number counts on the same key the easy door uses, so the two doors never answer differently about it
            $free = true;
            foreach ($owners !== [] ? array_map(static fn(array $o): string => 'a:' . (int) $o['id'], array_slice($owners, 0, 3)) : ['t:a:m' . $p10] as $key) {
                $free = EasyLogin::precount($key) && $free;
                EasyLogin::failed($key);
            }
            if ($free) {
                Security::hashPassword($pw);   // a locked number answers at once, known or not
            }
            Logger::audit('admin.portal_fail', 'admin', 'unknown', null, ['door' => $door], 'counter portal');
            return $free ? $bad : $locked;
        }
        // each try is counted before the password is checked (EasyLogin::precount), on every account of the number
        // an account already waiting is left out, so it neither blocks nor locks another one on the same number
        $all   = $cands;
        $cands = array_values(array_filter($cands, static fn(array $c): bool => !EasyLogin::lockedOut('a:' . (int) $c['id'])));
        if ($cands === []) {
            Logger::audit('admin.portal_locked', 'admin', (string) $all[0]['id'], null, ['door' => $door], 'counter portal: account waiting after 5 wrong tries');
            return $locked;
        }
        foreach ($cands as $c) {
            if (!EasyLogin::precount('a:' . (int) $c['id'])) {
                Logger::audit('admin.portal_locked', 'admin', (string) $c['id'], null, ['door' => $door], 'counter portal: account waiting after 5 wrong tries');
                return $locked;
            }
        }
        $hits = array_values(array_filter($cands, static fn(array $c): bool => (string) $c['password_hash'] !== ''
            && Security::verifyPassword($pw, (string) $c['password_hash'])));
        $weak = array_filter($cands, static fn(array $c): bool => self::isDefaultPassword((string) $c['full_name'], $pw)) !== [];
        if ($hits === [] || $weak) {
            foreach ($cands as $c) {
                EasyLogin::failed('a:' . (int) $c['id']);
            }
            Logger::audit('admin.portal_fail', 'admin', (string) $cands[0]['id'], null, ['door' => $door, 'default_password' => $weak], 'counter portal');
            // said only when the starter password is REALLY this account's: a guess never learns whose number it is
            return $weak && $hits !== []
                ? ['ok' => false, 'why' => 'default', 'go' => 'code', 'error' => 'यो पासवर्ड यहाँ चल्दैन — अफिसलाई तपाईंको आफ्नै पासवर्ड राख्न भन्नुहोस् · That starter password does not work here: ask the office to set your own.']
                : $bad;
        }
        foreach ($cands as $c) {
            EasyLogin::refund('a:' . (int) $c['id']);   // a right password costs nothing
        }

        // two accounts on one number with one password: the one that belongs to this counter
        $deskOf = static fn(array $c): string => (string) CounterDesk::forAdmin((int) $c['id'])['code'];
        $pick   = $hits[0];
        if ($desk !== null) {
            foreach ($hits as $c) {
                if (self::sameTown($deskOf($c), $desk)) {
                    $pick = $c;
                    break;
                }
            }
        }
        $id   = (int) $pick['id'];
        $role = (string) $pick['role'];
        $mine = $deskOf($pick);

        if (Auth::admin2faEnabled($id)) {
            return ['ok' => false, 'why' => '2fa', 'go' => 'office', 'error' => 'यो खाता अफिसको ढोकाबाट मात्र खुल्छ · This account signs in at the office door.'];
        }
        if ($desk !== null && !self::sameTown($mine, $desk)) {
            Logger::audit('admin.portal_wrong_desk', 'admin', (string) $id, null, ['door' => $desk['code'], 'desk' => $mine], 'counter portal: not this counter');
            if ($mine === '') {
                return ['ok' => false, 'why' => 'no_desk', 'go' => $role === 'counter' ? '' : self::AGENT,
                    'error' => 'तपाईंको खातामा काउन्टर राखिएको छैन — अफिसलाई भन्नुहोस् · No counter is set on your account: ask the office.'];
            }
            return ['ok' => false, 'why' => 'wrong_desk', 'go' => self::slugFor($mine) ?: self::AGENT,
                'error' => 'तपाईंको काउन्टर ' . CounterDesk::label($mine) . ' हो, यो होइन · Your counter is ' . CounterDesk::label($mine) . ', not this one.'];
        }
        if ($desk === null && $role === 'counter' && ($mine === '' || self::slugFor($mine) !== '')) {   // a counter whose town has no door of its own signs in here
            return ['ok' => false, 'why' => $mine === '' ? 'no_desk' : 'wrong_desk', 'go' => $mine === '' ? '' : self::slugFor($mine),
                'error' => $mine === ''
                    ? 'तपाईंको खातामा काउन्टर राखिएको छैन — अफिसलाई भन्नुहोस् · No counter is set on your account: ask the office.'
                    : 'आफ्नै काउन्टरबाट खोल्नुहोस् · Sign in at your own counter: ' . CounterDesk::label($mine)];
        }

        // owner's rule from the easy door: the office sets the password, nobody is forced to change it
        $a = Database::fetch('SELECT * FROM admins WHERE id = :i LIMIT 1', ['i' => $id]);
        if ($a === null || !hash_equals((string) $pick['password_hash'], (string) $a['password_hash'])) {
            return $bad;   // the office changed it this very second
        }
        if ((int) ($a['must_change_pw'] ?? 0) === 1) {
            Database::run('UPDATE admins SET must_change_pw = 0 WHERE id = :i', ['i' => $id]);
            $a['must_change_pw'] = 0;
        }
        try {
            Auth::openAdminWithoutPassword($a, 'portal');
        } catch (RuntimeException $e) {
            return ['ok' => false, 'why' => 'closed', 'error' => 'यो खाता अहिले खुल्दैन — अफिसमा भन्नुहोस् · ' . $e->getMessage()];
        }
        $home = self::home($role);
        if ((int) (Auth::admin()['id'] ?? 0) !== $id) {   // nobody is in, or still the person who was in before
            // held: the device limit the office set, or (portal_no_otp_on = 0) the WhatsApp code - both live on the old page
            return ['ok' => true, 'why' => 'held', 'redirect' => Auth::newDeviceHold() ? '/admin/login.php?step=admin_otp' : '/admin/login.php?step=devices'];
        }
        $s = &$_SESSION[ADMIN_SESSION_KEY];
        $s['qk_ok']       = true;   // no PIN / pattern set-up after this door
        $s['portal_door'] = $door;
        $s['ps_open']     = time();   // straight to work: the "Phone setup" page never opens itself after this door (its link stays in Alerts)
        Logger::audit('admin.portal_login', 'admin', (string) $id, null, ['door' => $door, 'desk' => $mine], 'counter portal: mobile + password');
        if (!empty($s['new_device'])) {
            self::ringNewDevice($a, $desk, $mine);
        }
        unset($s);
        return ['ok' => true, 'why' => 'in', 'redirect' => $home];
    }

    /** Where each role starts: the counter on its cash screen, the gate on the scanner. */
    public static function home(string $role): string
    {
        return match ($role) {
            'counter' => Auth::sellUrl() === '/admin/smartbook.php' ? '/admin/smartbook.php?mode=counter' : Auth::sellUrl(),
            'scanner' => '/admin/scan.php',
            default   => Auth::homeUrl(['role' => $role]),
        };
    }

    /** The office hears about a first sign-in from a new phone / PC - this door asks no WhatsApp code. */
    private static function ringNewDevice(array $a, ?array $desk, string $mine): void
    {
        try {
            require_once INCLUDE_PATH . '/adminalerts.php';
            $where = $desk !== null ? CounterDesk::label((string) $desk['code']) : ($mine !== '' ? CounterDesk::label($mine) : 'Agent');
            AdminAlerts::push('portal_new_device', 'नयाँ फोन / PC बाट लगइन · New device sign-in',
                (string) $a['full_name'] . ' — ' . $where . ' · ' . LoginLog::deviceLabel((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))
                . '. चिनेको होइन भने Sessions बाट बन्द गर्नुहोस् · Not known? End it in Sessions.',
                '/admin/sessions.php', '🔐');
        } catch (Throwable $e) {
            // never the reason a counter cannot open
        }
    }

    /* =================================================================
     *  The office sets a login (admin/portal-logins.php)
     * ================================================================= */

    /** A password that is easy to read out over the phone and not guessable: 3 letters + 3 digits + 3 letters (no 0/O, 1/l/i). */
    public static function makePassword(): string
    {
        $L = 'abcdefghjkmnpqrstuvwxyz';
        $D = '23456789';
        $p = static function (string $set, int $n): string {
            $o = '';
            for ($i = 0; $i < $n; $i++) {
                $o .= $set[random_int(0, strlen($set) - 1)];
            }
            return $o;
        };
        return $p($L, 3) . '-' . $p($D, 3) . '-' . $p($L, 3);
    }

    /** Why this password may not be used ('' = fine). */
    public static function passwordProblem(string $pw, string $fullName, string $p10): string
    {
        if (strlen($pw) < 8) {
            return 'पासवर्ड कम्तीमा ८ अक्षरको राख्नुहोस् · At least 8 characters.';
        }
        if (strlen($pw) > 72) {
            return 'पासवर्ड धेरै लामो भयो · Too long (72 at most).';
        }
        $low = mb_strtolower($pw);
        if (self::isDefaultPassword($fullName, $pw)) {
            return 'नाम@2026 सजिलै थाहा हुन्छ — अर्को राख्नुहोस् · FirstName@2026 is easy to guess: choose another.';
        }
        if (($p10 !== '' && str_contains($low, $p10)) || preg_match('/^(\d)\1+$/', $pw) === 1
            || in_array($low, ['12345678', '123456789', '1234567890', 'password', 'password1', 'password123', 'admin123', 'admin@123', 'shari@123', 'shari@2026', 'shreehari', 'counter123', 'agent123', 'qwerty123', '87654321'], true)) {
            return 'यो पासवर्ड सजिलै अनुमान हुन्छ — अर्को राख्नुहोस् · That password is easy to guess: choose another.';
        }
        return '';
    }

    /**
     * Set the mobile, the counter and (when given) the password of one agent / counter / scanner.
     * The CALLER owns the authorisation (Auth::mayEditCredentials) and the CSRF check.
     *
     * @param array{phone?: string, desk?: string, password?: string} $in omitted = left as it is
     * @return list<string> what changed: phone, country, desk, password
     * @throws RuntimeException with a user-safe message
     */
    public static function setLogin(int $adminId, array $in, int $by): array
    {
        require_once INCLUDE_PATH . '/easylogin.php';
        require_once INCLUDE_PATH . '/agentwallet.php';
        $a = Database::fetch('SELECT id, full_name, username, role, phone FROM admins WHERE id = :i LIMIT 1', ['i' => $adminId]);
        if ($a === null || !in_array((string) $a['role'], self::ROLES, true)) {
            throw new RuntimeException('यो खाता यहाँबाट बदलिँदैन · Only agents, counters and scanners are set here.');
        }
        $changed = [];
        $phone   = null;
        $p10     = normalisePhone((string) ($a['phone'] ?? ''));
        $cc      = null;
        if (array_key_exists('phone', $in)) {
            $new = self::mobile10((string) $in['phone']);
            if ($new === '') {
                throw new RuntimeException('१० अङ्कको मोबाइल नम्बर लेख्नुहोस् · Type a 10-digit mobile number.');
            }
            if ($new !== $p10) {
                foreach (Auth::adminsByPhone($new) as $o) {
                    if ((int) $o['id'] !== $adminId && in_array((string) $o['role'], self::ROLES, true)) {
                        throw new RuntimeException('यो नम्बर ' . (string) $o['full_name'] . ' को खातामा छ · That number is already on the account of ' . (string) $o['full_name'] . '.');
                    }
                }
                $phone = $new;
                $p10   = $new;
            }
            $was = (string) Database::scalar('SELECT country_code FROM admin_profiles WHERE admin_id = :i', ['i' => $adminId], '');
            $typ = self::typedCountry((string) $in['phone']);
            if ($typ !== $was && ($typ !== '' || $phone !== null)) {
                $cc = $typ;   // a new number never keeps the old number's country
            }
        }
        $desk = null;
        if (array_key_exists('desk', $in)) {
            $code = strtoupper(trim((string) $in['desk']));
            $d    = $code === '' ? null : CounterDesk::get($code);
            if ($code !== '' && $code !== (string) CounterDesk::forAdmin($adminId)['code'] && ($d === null || (int) ($d['is_active'] ?? 0) !== 1)) {
                throw new RuntimeException('यो काउन्टर छैन · No such counter.');
            }
            if ($code === '' && (string) $a['role'] === 'counter') {
                throw new RuntimeException('काउन्टर स्टाफको काउन्टर छान्नुहोस् · Choose a counter for a counter login.');
            }
            if ($code !== (string) CounterDesk::forAdmin($adminId)['code']) {
                $desk = ['counter_code' => $code, 'counter_name' => $d !== null ? (string) $d['name'] : ''];
            }
        }
        $pw = (string) ($in['password'] ?? '');
        if ($pw !== '' && ($why = self::passwordProblem($pw, (string) $a['full_name'], $p10)) !== '') {
            throw new RuntimeException($why);
        }

        if ($phone !== null) {
            Database::update('admins', ['phone' => $phone], 'id = :i', ['i' => $adminId]);
            Logger::audit('staff.portal_phone', 'admin', (string) $adminId, ['phone' => (string) ($a['phone'] ?? '')], ['phone' => $phone], 'counter portal: mobile set by #' . $by);
            $changed[] = 'phone';
        }
        if ($cc !== null) {
            AgentWallet::saveProfile($adminId, ['country_code' => $cc]);
            $changed[] = 'country';
        }
        if ($desk !== null) {
            AgentWallet::saveProfile($adminId, $desk);
            Logger::audit('staff.setcounter', 'admin', (string) $a['username'], null, ['counter' => $desk['counter_code']], 'counter portal: counter set by #' . $by);
            $changed[] = 'desk';
        }
        if ($pw !== '') {
            Auth::setStaffCredentials($adminId, ['password' => $pw, 'must_change' => false], $by);   // ends the old sessions
            EasyLogin::markChanged($adminId);   // FirstName@2026 stops opening it at every other door too
            self::clearLock($adminId);
            $changed[] = 'password';
        }
        return $changed;
    }

    /** A new password (or the office's Unlock) ends the 5-wrong-tries wait. */
    public static function clearLock(int $adminId): void
    {
        Database::run('DELETE FROM rate_limits WHERE bucket = :b AND identifier = :i', ['b' => EasyLogin::LOCK_BUCKET, 'i' => 'a:' . $adminId]);
        Database::run('UPDATE admins SET failed_logins = 0, locked_until = NULL WHERE id = :i', ['i' => $adminId]);
    }

    /**
     * A new counter / scanner login in one step (an agent is made by AgentWallet::createAgent).
     *
     * @throws RuntimeException with a user-safe message
     */
    public static function createPerson(string $role, string $name, string $mobile, string $deskCode, string $pw, int $by): int
    {
        require_once INCLUDE_PATH . '/easylogin.php';
        require_once INCLUDE_PATH . '/agentwallet.php';
        if (!in_array($role, self::ROLES, true)) {
            throw new RuntimeException('काम छान्नुहोस् · Choose agent, counter or scanner.');
        }
        $name = trim(Security::clean($name, 120));
        if (mb_strlen($name) < 2) {
            throw new RuntimeException('पूरा नाम लेख्नुहोस् · Type the full name.');
        }
        $p10 = self::mobile10($mobile);
        if ($p10 === '') {
            throw new RuntimeException('१० अङ्कको मोबाइल नम्बर लेख्नुहोस् · Type a 10-digit mobile number.');
        }
        foreach (Auth::adminsByPhone($p10) as $o) {
            if (in_array((string) $o['role'], self::ROLES, true)) {
                throw new RuntimeException('यो नम्बर ' . (string) $o['full_name'] . ' को खातामा छ · That number is already on the account of ' . (string) $o['full_name'] . '.');
            }
        }
        $desk = $deskCode === '' ? null : CounterDesk::get(strtoupper(trim($deskCode)));
        if ($desk === null && ($deskCode !== '' || $role === 'counter')) {
            throw new RuntimeException('काउन्टर छान्नुहोस् · Choose a counter.');
        }
        if (($why = self::passwordProblem($pw, $name, $p10)) !== '') {
            throw new RuntimeException($why);
        }
        if ($role === 'agent') {
            $id = AgentWallet::createAgent($name, $p10, AgentWallet::KIND_PERSON, '', null, $by, ['password' => $pw, 'no_welcome' => true]);
        } else {
            $base = ($role === 'counter' ? 'counter.' : 'scan.') . $p10;
            $user = $base;
            for ($n = 2; Database::exists('SELECT 1 FROM admins WHERE username = :u LIMIT 1', ['u' => $user]); $n++) {
                $user = $base . '.' . $n;
            }
            $id = (int) Database::insert('admins', [
                'username' => $user, 'password_hash' => Security::hashPassword($pw), 'full_name' => $name,
                'phone' => $p10, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0,
            ]);
            Logger::audit('staff.create', 'admin', $user, null, ['role' => $role], 'counter portal: new login by #' . $by);
        }
        if (($cc = self::typedCountry($mobile)) !== '') {
            AgentWallet::saveProfile($id, ['country_code' => $cc]);
        }
        if ($desk !== null) {
            AgentWallet::saveProfile($id, ['counter_code' => (string) $desk['code'], 'counter_name' => (string) $desk['name']]);
            Logger::audit('staff.setcounter', 'admin', (string) $id, null, ['counter' => (string) $desk['code']], 'counter portal: counter set at creation');
        }
        EasyLogin::markChanged($id);
        return $id;
    }

    /**
     * Everybody whose only gap is the password gets one of their own (25 Dec 2026, portal2): the
     * office presses once instead of opening 22 forms. Someone who already has their own password is
     * never touched, so pressing it again changes nobody. The caller shows the passwords once.
     *
     * @return array{done: array<int, string>, failed: array<int, string>} admin id => password / reason
     */
    public static function fillPasswords(int $by): array
    {
        $out = ['done' => [], 'failed' => []];
        foreach (Database::fetchAll(
            "SELECT a.id, a.phone, a.role, a.pw_is_default, a.password_hash, COALESCE(p.counter_code, '') AS counter_code
               FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
              WHERE a.is_active = 1 AND a.role IN ('agent', 'counter', 'scanner') ORDER BY a.id"
        ) as $a) {
            if (self::missing($a) !== 'password') {
                continue;
            }
            $pw = self::makePassword();
            try {
                self::setLogin((int) $a['id'], ['password' => $pw], $by);
                $out['done'][(int) $a['id']] = $pw;
            } catch (RuntimeException $e) {
                $out['failed'][(int) $a['id']] = $e->getMessage();   // the others still get theirs
            } catch (Throwable $e) {
                Logger::error('portal fillPasswords', ['id' => (int) $a['id'], 'e' => $e->getMessage()]);
                $out['failed'][(int) $a['id']] = 'सेभ भएन · Not saved.';
            }
        }
        return $out;
    }

    /**
     * Is this account ready for the door? '' = ready, else what is missing.
     *
     * @param array<string, mixed> $a admins row with pw_is_default / desk
     */
    public static function missing(array $a): string
    {
        if (self::mobile10((string) ($a['phone'] ?? '')) === '') {
            return 'phone';
        }
        if ((int) ($a['pw_is_default'] ?? 0) === 1 || (string) ($a['password_hash'] ?? '') === '') {
            return 'password';
        }
        if ((string) ($a['counter_code'] ?? '') === '' && (string) ($a['role'] ?? '') === 'counter') {
            return 'desk';
        }
        return '';
    }
}
