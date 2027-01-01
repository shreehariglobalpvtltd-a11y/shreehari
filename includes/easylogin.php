<?php
/**
 * =====================================================================
 *  EasyLogin - ONE simple door for every staff face (25 Nov 2026).
 *
 *  Owner: "login system saroi jhau bhayo - only code ra admin le rakheko password le
 *  khulos, no more extra. Suruma mode: agent / admin / driver-conductor / staff / counter.
 *  Username = mobile number, or the code - SHG001 bhaye '1' matra lekhe pani hune.
 *  Default password = manchhe ko pahilo naam @ 2026; user le chahe badalna milne;
 *  admin le request pachhi reset garera pheri yei."
 *
 *    mode      agent | admin | staff | counter | driver - only says which numbering a bare
 *              number means (agent SHG-0001, staff SHG-S-0001, driver no. 1). What the
 *              person may do is still their own account's role, server-side.
 *    username  10-digit mobile, or the code / number, or a plain username.
 *    password  the account's own password (or a driver's PIN), OR - while that account is
 *              still on the default (pw_is_default = 1, never for superadmin) - FirstName@2026
 *              (case does not matter). The person may change it (then the default stops);
 *              admin "Reset" puts it back (admin/login-reset.php).
 *
 *  Nothing else: no OTP, WhatsApp code, PIN-pattern setup or security question. Kept: 5 wrong
 *  tries per account -> 15 min wait, 30 per IP in 10 min, every sign-in / failure audited.
 *  Switches: login_easy_on (this door is the default), login_default_pw_on (FirstName@2026).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class EasyLogin
{
    public const MODES = ['agent', 'admin', 'staff', 'counter', 'driver'];
    public const YEAR  = '2026';

    public static function on(): bool
    {
        return Settings::getBool('login_easy_on', true);
    }

    public static function defaultOn(): bool
    {
        return Settings::getBool('login_default_pw_on', true);
    }

    /** "Ram Bahadur Thapa" -> "Ram@2026"; '' when there is no usable first name. */
    public static function defaultFor(string $fullName): string
    {
        $first = (string) (preg_split('/\s+/u', trim($fullName))[0] ?? '');
        $first = (string) preg_replace('/[^\p{L}\p{M}]/u', '', $first)   /* app1226: दिलीप lost its vowel signs and became दलप */;
        if ($first === '') {
            return '';
        }
        return mb_strtoupper(mb_substr($first, 0, 1)) . mb_strtolower(mb_substr($first, 1)) . '@' . self::YEAR;
    }

    private static function hasCol(string $table, string $col): bool
    {
        static $memo = [];
        $k = $table . '.' . $col;
        if (!array_key_exists($k, $memo)) {
            try {
                $memo[$k] = (int) Database::scalar(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c',
                    ['t' => $table, 'c' => $col], 0) > 0;
            } catch (Throwable) {
                $memo[$k] = false;
            }
        }
        return $memo[$k];
    }

    /** May this admins row still open with FirstName@2026? */
    public static function adminDefaultActive(array $a): bool
    {
        if (!self::defaultOn() || (string) ($a['role'] ?? '') === 'superadmin') {
            return false;   // the owner's own account always keeps its own password
        }
        return !self::hasCol('admins', 'pw_is_default') || (int) ($a['pw_is_default'] ?? 1) === 1;
    }

    public static function driverDefaultActive(array $d): bool
    {
        if (!self::defaultOn()) {
            return false;
        }
        return !self::hasCol('drivers', 'pw_is_default') || (int) ($d['pw_is_default'] ?? 1) === 1;
    }

    /* =================================================================
     *  Finding the account
     * ================================================================= */

    private static function digits(string $s): string
    {
        return (string) preg_replace('/\D/', '', $s);
    }

    /** The admins row the mode + typed name point at, or null. */
    public static function findAdmin(string $mode, string $raw): ?array
    {
        $raw = trim(Security::clean($raw, 80));
        if ($raw === '') {
            return null;
        }
        $d = self::digits($raw);
        // a mobile number: the one active account on it (several -> the mode's role first)
        if (strlen($d) >= 10 && preg_match('/^[+\d\s\-().]+$/', $raw) === 1) {
            $p = normalisePhone($raw);
            if ($p !== '' && strlen($p) === 10) {
                $rows = Auth::adminsByPhone($p);
                if (count($rows) > 1) {
                    $want = match ($mode) { 'agent' => ['agent'], 'counter' => ['counter'], default => [] };
                    $pick = array_values(array_filter($rows, static fn(array $r): bool => in_array((string) ($r['role'] ?? ''), $want, true)));
                    $rows = count($pick) === 1 ? $pick : $rows;
                }
                if (count($rows) === 1) {
                    return Database::fetch('SELECT * FROM admins WHERE id = :i LIMIT 1', ['i' => (int) $rows[0]['id']]);
                }
            }
            return null;
        }
        // a bare number / SHG001 / SHG-S-0003: the mode says which numbering
        if (preg_match('/^(?:SHG[\s\-]*)?(S[\s\-]*)?0*(\d{1,6})$/i', $raw, $m) === 1 && (int) $m[2] > 0) {
            $n = (int) $m[2];
            $staffNo = trim((string) $m[1]) !== '' || $mode === 'staff';
            if (!$staffNo) {
                try {
                    require_once __DIR__ . '/agentwallet.php';
                    $aid = AgentWallet::adminForAgentCode($n);
                    if ($aid !== null) {
                        return Database::fetch('SELECT * FROM admins WHERE id = :i LIMIT 1', ['i' => $aid]);
                    }
                } catch (Throwable) {
                }
            }
            try {
                $row = Database::fetch('SELECT a.* FROM ap_members m JOIN admins a ON a.id = m.admin_id WHERE m.staff_no = :n LIMIT 1', ['n' => $n]);
                if ($row !== null) {
                    return $row;
                }
            } catch (Throwable) {
            }
        }
        $u   = Auth::resolveLoginId($raw);
        $row = $u === '' ? null : Database::fetch('SELECT * FROM admins WHERE username = :u LIMIT 1', ['u' => $u]);
        if ($row !== null) {
            return $row;
        }
        // lg1 (31 Dec 2026, owner: "name password le"): the full name, when exactly one active account has it
        $same = Database::fetchAll('SELECT * FROM admins WHERE is_active = 1 AND full_name = :n LIMIT 2', ['n' => $raw]);
        return count($same) === 1 ? $same[0] : null;
    }

    /** The drivers row (driver / co-driver / conductor / host) for a mobile or a driver number. */
    public static function findDriver(string $raw): ?array
    {
        $raw = trim(Security::clean($raw, 40));
        $d = self::digits($raw);
        try {
            if (strlen($d) >= 10) {
                $p = normalisePhone($raw);
                return $p === '' ? null : Database::fetch('SELECT * FROM drivers WHERE phone = :p AND is_active = 1 LIMIT 1', ['p' => $p]);
            }
            if (preg_match('/^(?:D[\s\-]*)?0*(\d{1,6})$/i', $raw, $m) === 1 && (int) $m[1] > 0) {
                return Database::fetch('SELECT * FROM drivers WHERE id = :i AND is_active = 1 LIMIT 1', ['i' => (int) $m[1]]);
            }
        } catch (Throwable) {
        }
        return null;
    }

    /* =================================================================
     *  Checking the password
     * ================================================================= */

    public static function adminPasswordOk(array $a, string $pw): bool
    {
        if ($pw === '') {
            return false;
        }
        $hash = (string) ($a['password_hash'] ?? '');
        if ($hash !== '' && Security::verifyPassword($pw, $hash)) {
            return true;
        }
        if (self::adminDefaultActive($a)) {
            $def = self::defaultFor((string) ($a['full_name'] ?? ''));
            return $def !== '' && mb_strtolower($pw) === mb_strtolower($def);
        }
        return false;
    }

    public static function driverPasswordOk(array $d, string $pw): bool
    {
        if ($pw === '') {
            return false;
        }
        $hash = (string) ($d['pin_hash'] ?? '');
        if ($hash !== '' && Security::verifyPassword($pw, $hash)) {
            return true;
        }
        if (self::driverDefaultActive($d)) {
            $def = self::defaultFor((string) ($d['full_name'] ?? ''));
            return $def !== '' && mb_strtolower($pw) === mb_strtolower($def);
        }
        return false;
    }

    /* =================================================================
     *  Lockout keys (29 Nov 2026, fx5 auth)
     *
     *  The "5 wrong tries -> 15 min" lock used to be keyed on the text exactly as typed, so
     *  "7", "07", "SHG-007" (or +91 / 0 / spaces on a mobile, or "D12" / "0012" for a driver)
     *  each got their own 5 tries for ONE account. Now the lock is keyed on the account the
     *  text opens ('a:<admins.id>' / 'd:<drivers.id>'), shared by every mode and by the
     *  driver app door (api/driver.php); text that opens no account falls into a bucket of its
     *  canonical form, so respelling an unknown name does not reset it either.
     *  Switch: login_lock_by_account_on (default ON - security fix; 0 = the old raw-text key).
     * ================================================================= */

    public const LOCK_BUCKET = 'login_acct_lock';   // failures only, per account
    public const LOCK_TRIES  = 5;
    public const LOCK_SEC    = 900;

    public static function lockByAccountOn(): bool
    {
        return Settings::getBool('login_lock_by_account_on', true);
    }

    /**
     * One spelling for everything findAdmin() / findDriver() treat as the same input:
     *   'm<10 digits>'  a mobile (+91 / +977 / 00 / leading 0 / spaces / dashes stripped)
     *   'n<number>'     an agent code / driver number (SHG / D prefix and leading zeros dropped)
     *   's<number>'     a staff number (SHG-S-0003, or a bare number in staff mode)
     *   'u<text>'       anything else, lower case, no spaces
     */
    public static function canonical(string $mode, string $raw): string
    {
        $raw = mb_strtolower(trim(Security::clean($raw, 80)));
        $d   = self::digits($raw);
        if (strlen($d) >= 10 && ($mode === 'driver' || preg_match('/^[+\d\s\-().]+$/', $raw) === 1)) {
            return 'm' . normalisePhone($raw);
        }
        if ($mode === 'driver') {
            if (preg_match('/^(?:d[\s\-]*)?0*(\d{1,6})$/', $raw, $m) === 1 && (int) $m[1] > 0) {
                return 'n' . (int) $m[1];
            }
        } elseif (preg_match('/^(?:shg[\s\-]*)?(s[\s\-]*)?0*(\d{1,6})$/', $raw, $m) === 1 && (int) $m[2] > 0) {
            return ((trim((string) $m[1]) !== '' || $mode === 'staff') ? 's' : 'n') . (int) $m[2];
        }
        return 'u' . (string) preg_replace('/\s+/u', '', $raw);
    }

    /** 'a:<id>' / 'd:<id>' for a found account, else 't:a:<canonical>' / 't:d:<canonical>'. */
    public static function lockKey(string $mode, string $raw, ?array $row): string
    {
        $drv = $mode === 'driver';
        if ($row !== null && (int) ($row['id'] ?? 0) > 0) {
            return ($drv ? 'd:' : 'a:') . (int) $row['id'];
        }
        return 't:' . ($drv ? 'd:' : 'a:') . mb_substr(self::canonical($mode, $raw), 0, 120);
    }

    /** Is this key serving a lockout right now? (A read only - counts nothing; fails open like rateLimit.) */
    public static function lockedOut(string $key, string $bucket = self::LOCK_BUCKET): bool
    {
        try {
            $until = (string) Database::scalar(
                'SELECT blocked_until FROM rate_limits WHERE bucket = :b AND identifier = :i LIMIT 1',
                ['b' => $bucket, 'i' => $key], '');
            return $until !== '' && strtotime($until) > time();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Count one wrong try against the key. The LOCK_TRIES-th wrong try inside LOCK_SEC starts a
     * LOCK_SEC wait. Returns false once the key is locked.
     */
    public static function countFail(string $key, string $bucket = self::LOCK_BUCKET, int $tries = self::LOCK_TRIES, int $window = self::LOCK_SEC, int $lock = self::LOCK_SEC): bool
    {
        try {
            // rateLimit blocks when hits > max, so max = tries - 1 makes the tries-th failure the last one
            return Security::rateLimit($bucket, $key, max(0, $tries - 1), $window, $lock);
        } catch (Throwable) {
            return true;
        }
    }

    /* 29 Nov 2026 (fx5 review): "read the lock, check the password, then count" let a burst through -
       every request read "not locked" before any of them was counted, so 30 at once from one IP got
       30 guesses. Now each try is counted BEFORE the password is checked, in the one atomic upsert of
       Security::rateLimit: of any burst at most LOCK_TRIES get as far as the password check. A right
       password takes its hit back (refund), so right tries still cost nothing; a wrong one starts the
       wait as soon as LOCK_TRIES wrong tries are in (failed), so the 5th wrong try is the last. */

    /** Count this try before the password is checked. false = the key is waiting: refuse, check nothing. */
    public static function precount(string $key, string $bucket = self::LOCK_BUCKET, int $tries = self::LOCK_TRIES, int $window = self::LOCK_SEC, int $lock = self::LOCK_SEC): bool
    {
        try {
            return Security::rateLimit($bucket, $key, max(1, $tries), $window, $lock);
        } catch (Throwable) {
            return true;   // fails open like rateLimit itself
        }
    }

    /** The password was right: take back the hit precount() made. */
    public static function refund(string $key, string $bucket = self::LOCK_BUCKET): void
    {
        try {
            Database::run('UPDATE rate_limits SET hits = IF(hits > 0, hits - 1, 0) WHERE bucket = :b AND identifier = :i',
                ['b' => $bucket, 'i' => $key]);
        } catch (Throwable) {
        }
    }

    /**
     * The password was wrong (its hit is already in): once LOCK_TRIES wrong tries are counted, start the
     * wait now. Returns false when the key is waiting after this try.
     */
    public static function failed(string $key, string $bucket = self::LOCK_BUCKET, int $tries = self::LOCK_TRIES, int $lock = self::LOCK_SEC): bool
    {
        try {
            $now = date('Y-m-d H:i:s');
            Database::run('UPDATE rate_limits SET blocked_until = :u
                            WHERE bucket = :b AND identifier = :i AND hits >= :t
                              AND (blocked_until IS NULL OR blocked_until <= :n)',
                ['u' => date('Y-m-d H:i:s', time() + $lock), 'b' => $bucket, 'i' => $key, 't' => max(1, $tries), 'n' => $now]);
        } catch (Throwable) {
            return true;
        }
        return !self::lockedOut($key, $bucket);
    }

    /* =================================================================
     *  The door
     * ================================================================= */

    /**
     * @return array{ok: bool, error?: string, redirect?: string}
     */
    public static function attempt(string $mode, string $user, string $pw, int $personId = 0): array
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : 'agent';
        $bad  = ['ok' => false, 'error' => 'कोड / मोबाइल वा पासवर्ड मिलेन · Code / mobile or password did not match.'];
        $ip   = Security::clientIp();
        if (!Security::rateLimit('easy_login_ip', $ip, 30, 600, 600)) {
            return ['ok' => false, 'error' => 'धेरै पटक प्रयास भयो — १० मिनेटपछि · Too many tries, wait 10 minutes.'];
        }
        $locked = ['ok' => false, 'error' => '५ पटक गलत भयो — १५ मिनेटपछि फेरि, वा "पासवर्ड बिर्सनुभयो?" थिच्नुहोस् · 5 wrong tries: wait 15 minutes, or use Forgot password.'];
        $byAcct = self::lockByAccountOn();
        if (!$byAcct) {   // the old lock (switch off): the text as typed, every try counted
            $key = $mode . ':' . mb_strtolower(trim($user));
            if (!Security::rateLimit('easy_login_acct', $key, 5, 900, 900)) {
                return $locked;
            }
        }
        /* fx5: find the account first, then lock on it (a correct password while locked is refused too,
           so the lock cannot be used to test passwords). Text that opens no account: its canonical form,
           every try counted. */
        $row = null;
        if ($personId > 0 && $mode !== 'driver') {   // bk1: a name tapped on this browser is that account, not a guess from its username
            require_once __DIR__ . '/quickunlock.php';
            $row = in_array($personId, array_column(QuickUnlock::people(), 'id'), true) ? Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $personId]) : null;
        }
        $row ??= $mode === 'driver' ? self::findDriver($user) : self::findAdmin($mode, $user);
        $lockKey = self::lockKey($mode, $user, $row);
        if ($byAcct) {
            if ($row === null) {
                if (!Security::rateLimit('easy_login_acct', $lockKey, 5, 900, 900)) {
                    return $locked;
                }
            } elseif (!self::precount($lockKey)) {   // counted before the password check (one atomic step)
                Logger::audit(($mode === 'driver' ? 'driver' : 'admin') . '.easy_login_locked', $mode === 'driver' ? 'driver' : 'admin',
                    (string) $row['id'], null, ['mode' => $mode], 'easy login: account waiting after 5 wrong tries');
                return $locked;
            }
        }

        if ($mode === 'driver') {
            $d = $row;
            if ($d === null || !self::driverPasswordOk($d, $pw)) {
                Logger::audit('driver.easy_login_fail', 'driver', $d !== null ? (string) $d['id'] : 'unknown', null, ['mode' => $mode], 'easy login');
                if ($byAcct && $d !== null) {
                    self::failed($lockKey);   // this try still says "did not match"; the next one waits (same as an unknown name)
                }
                return $bad;
            }
            if ($byAcct) {
                self::refund($lockKey);   // a right password costs nothing
            }
            require_once __DIR__ . '/driverauth.php';
            $code = DriverAuth::pairCode((int) $d['id']);
            Logger::audit('driver.easy_login', 'driver', (string) $d['id'], null, null, 'easy login -> driver app');
            return ['ok' => true, 'redirect' => '/driver/?pair=' . rawurlencode($code)];
        }

        $a = $row;
        if ($a === null || (int) ($a['is_active'] ?? 0) !== 1 || !self::adminPasswordOk($a, $pw)) {
            Logger::audit('admin.easy_login_fail', 'admin', $a !== null ? (string) $a['id'] : 'unknown', null, ['mode' => $mode], 'easy login');
            if ($byAcct && $a !== null) {
                self::failed($lockKey);
            }
            return $bad;
        }
        if ($byAcct) {
            self::refund($lockKey);   // a right password costs nothing
        }
        $def = self::defaultFor((string) ($a['full_name'] ?? ''));
        Auth::$typedDefault = $def !== '' && mb_strtolower($pw) === mb_strtolower($def);   // lg1: Auth::holdForNewDevice
        // owner: changing the password is the person's choice, never forced at this door
        if ((int) ($a['must_change_pw'] ?? 0) === 1) {
            Database::run('UPDATE admins SET must_change_pw = 0 WHERE id = :i', ['i' => (int) $a['id']]);
            $a['must_change_pw'] = 0;
        }
        // an account that never had a password (PIN-only agents): the default it just proved becomes it
        if ((string) ($a['password_hash'] ?? '') === '') {
            $h = Security::hashPassword($pw);
            Database::update('admins', ['password_hash' => $h], 'id = :i', ['i' => (int) $a['id']]);
            $a['password_hash'] = $h;
        }
        if (Auth::admin2faEnabled((int) $a['id'])) {   // lg1: a 2FA account goes on to its code step instead of a dead end
            $r2 = Auth::adminLogin((string) $a['username'], $pw);
            return !empty($r2['twofa']) || !empty($r2['ok']) ? ['ok' => true, 'redirect' => !empty($r2['twofa']) ? '/admin/login.php?step=admin_otp' : Auth::homeUrl($a)] : $bad;
        }
        try {
            Auth::openAdminWithoutPassword($a, 'easy');
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION[ADMIN_SESSION_KEY]) && is_array($_SESSION[ADMIN_SESSION_KEY])) {
            $_SESSION[ADMIN_SESSION_KEY]['qk_ok'] = true;   // no PIN / pattern setup after this door
        }
        Logger::audit('admin.easy_login', 'admin', (string) $a['id'], null, ['mode' => $mode], 'easy login');
        return ['ok' => true, 'redirect' => self::homeFor($a, $mode)];
    }

    /**
     * bk1 (1 Jan 2027): a name this browser remembers (QuickUnlock::people) + its PIN. Same tries, lock,
     * 2FA and device steps as every PIN door; an id that is not on this browser's own list is refused.
     * @return array{ok: bool, error?: string, redirect?: string}
     */
    public static function pinAttempt(int $id, string $pin): array
    {
        require_once __DIR__ . '/quickunlock.php';
        require_once __DIR__ . '/loginlog.php';
        $who = array_values(array_filter(QuickUnlock::people(), static fn(array $p): bool => $p['id'] === $id && $p['pin']))[0] ?? null;
        if ($who === null) {
            return ['ok' => false, 'error' => 'एक पटक पासवर्डले खोल्नुहोस् · Please use your password once.'];
        }
        $m = QuickUnlock::match([$id], 'pin', $pin);
        if (!$m['ok']) {
            $until = QuickUnlock::lockedUntil($id);
            LoginLog::record($who['username'], $until > 0 ? 'locked' : 'bad_password', $id, 'pin');
            return ['ok' => false, 'error' => $until > 0
                ? 'PIN ५ पटक मिलेन — ' . max(1, (int) ceil(($until - time()) / 60)) . ' मिनेटपछि, वा पासवर्डले खोल्नुहोस् · PIN is paused, use your password.'
                : (str_contains((string) ($m['error'] ?? ''), 'Too many') ? (string) $m['error'] : 'PIN मिलेन · Wrong PIN.')];
        }
        return self::openPin($m['admin']);
    }

    /* =================================================================
     *  lp1 (1 Jan 2027, owner: "admin ko password - select admin, 4 anka ko PIN le khulne; agent, counter
     *  haru ma ni tei"): on a browser nobody signed in on, the page asks who (Admin / Counter / Agent) and
     *  then only the PIN. No name or list of people is shown: Admin is one button, the counters are already
     *  public, an agent types their own mobile or ID. Switch: login_pick_pin_on (default 1).
     * ================================================================= */

    public const PICKS = ['admin', 'counter', 'agent'];
    /* The admin's PIN is four digits behind a public page: from a browser the admin never used, 4 wrong tries
       a day and then only the password. Under MAX_FAILS, so a stranger alone never pauses the admin's own PIN. */
    private const ADMIN_TRIES = 4;
    private const ADMIN_SEC   = 86400;

    public static function pickOn(): bool
    {
        require_once __DIR__ . '/quickunlock.php';
        return QuickUnlock::peopleOn() && Settings::getBool('login_pick_pin_on', true);
    }

    /** The superadmins the Admin button stands for: active, with a PIN. @return list<int> */
    public static function adminIds(): array
    {
        return array_map('intval', array_column(Database::fetchAll(
            "SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 AND COALESCE(pin_hash, '') <> '' ORDER BY id"), 'id'));
    }

    /**
     * false = this browser has used up the admin's tries for today: only the password opens it. Counted before the
     * PIN is looked at; a right PIN takes its try back (adminPinOk).
     * @param list<int> $ids
     */
    public static function adminPinAllowed(array $ids): bool
    {
        foreach (array_intersect($ids, self::adminIds()) as $id) {
            if (!self::knownHere($id) && !self::precount('a:' . $id, 'pick_pin_admin', self::ADMIN_TRIES, self::ADMIN_SEC, self::ADMIN_SEC)) {
                return false;
            }
        }
        return true;
    }

    /** @param list<int> $ids */
    public static function adminPinOk(array $ids): void
    {
        foreach (array_intersect($ids, self::adminIds()) as $id) {
            if (!self::knownHere($id)) {
                self::refund('a:' . $id, 'pick_pin_admin');
            }
        }
    }

    private static function knownHere(int $id): bool
    {
        require_once __DIR__ . '/quickunlock.php';
        return in_array($id, array_column(QuickUnlock::people(), 'id'), true) || (int) (QuickUnlock::rememberedDevice()['id'] ?? 0) === $id;
    }

    /**
     * @param string $who the counter's code, or the agent's mobile / ID; not read for 'admin'
     * @return array{ok: bool, error?: string, redirect?: string}
     */
    public static function pickAttempt(string $pick, string $who, string $pin): array
    {
        require_once __DIR__ . '/quickunlock.php';
        require_once __DIR__ . '/loginlog.php';
        if (!self::pickOn() || !in_array($pick, self::PICKS, true)) {
            return ['ok' => false, 'error' => 'पासवर्डले खोल्नुहोस् · Please use your password.'];
        }
        $wait = ['ok' => false, 'error' => 'धेरै पटक गलत भयो — पासवर्डले खोल्नुहोस् · Too many wrong tries, use your password.'];
        if (!Security::rateLimit('easy_login_ip', Security::clientIp(), 30, 600, 600)) {
            return ['ok' => false, 'error' => 'धेरै पटक प्रयास भयो — १० मिनेटपछि · Too many tries, wait 10 minutes.'];
        }
        if ($pick === 'counter') {
            require_once __DIR__ . '/deskpin.php';
            try {
                $r = DeskPin::open($who, $pin);
            } catch (RuntimeException $e) {
                $r = ['ok' => false, 'error' => $e->getMessage()];
            }
            if (empty($r['ok']) && !empty($r['full'])) {
                return ['ok' => true, 'redirect' => '/admin/login.php?step=admin_otp'];   // the PIN was right, a code is still asked
            }
            return empty($r['ok']) ? ['ok' => false, 'error' => (string) $r['error']]
                : ['ok' => true, 'redirect' => self::homeFor(['role' => 'counter'], 'counter')];
        }
        $ids  = $pick === 'admin' ? self::adminIds() : self::pinIds($who);
        $name = $pick === 'admin' ? 'admin' : mb_substr(trim($who), 0, 60);
        $no   = ['ok' => false, 'error' => $pick === 'admin' ? 'PIN मिलेन · Wrong PIN.'
            : 'नम्बर वा PIN मिलेन। PIN नभए पासवर्डले खोल्नुहोस् · Number or PIN did not match. No PIN yet? Use your password.'];
        if (!Security::rateLimit('pick_pin_try', $pick . ':' . self::canonical('agent', $name), 12, 900, 900) || !self::adminPinAllowed($ids)) {
            LoginLog::record($name, 'locked', $ids[0] ?? null, 'pin');
            return $wait;
        }
        if ($ids === []) {
            Security::rateLimit('quick_unlock', Security::clientIp(), 20, 900, 900);   // an unknown number spends the same budget
            LoginLog::record($name, 'unknown_user', null, 'pin');
            return $no;
        }
        $m = QuickUnlock::match($ids, 'pin', $pin);
        if (!$m['ok']) {
            $until = max(array_map(static fn(int $i): int => QuickUnlock::lockedUntil($i), $ids));
            LoginLog::record($name, $until > 0 ? 'locked' : 'bad_password', $ids[0], 'pin');
            return $until > 0 || str_contains((string) ($m['error'] ?? ''), 'Too many') ? $wait
                : (str_contains((string) ($m['error'] ?? ''), 'more than one ID') ? $m : $no);
        }
        self::adminPinOk([(int) $m['admin']['id']]);
        return self::openPin($m['admin']);
    }

    /** The active accounts a typed mobile / ID names (several IDs on one mobile: the PIN picks). @return list<int> */
    private static function pinIds(string $who): array
    {
        $who = trim(Security::clean($who, 80));
        if (preg_match('/^[+\d\s\-().]{10,}$/', $who) === 1 && strlen(self::digits($who)) >= 10) {
            $p = normalisePhone($who);
            return strlen($p) === 10 ? array_map('intval', array_column(Auth::adminsByPhone($p), 'id')) : [];
        }
        $a = self::findAdmin('agent', $who);
        return $a !== null && (int) $a['is_active'] === 1 ? [(int) $a['id']] : [];
    }

    /** The PIN was right: open it, or hand over to the code / device step. @param array<string, mixed> $a */
    private static function openPin(array $a): array
    {
        if ((int) ($a['must_change_pw'] ?? 0) === 1 && (string) ($a['role'] ?? '') !== 'superadmin') {   // never forced at this door (as with the password)
            Database::run('UPDATE admins SET must_change_pw = 0 WHERE id = :i', ['i' => (int) $a['id']]);
            $a['must_change_pw'] = 0;
        }
        try {
            $r = Auth::openAfterQuick($a, 'pin');
        } catch (RuntimeException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
        return ['ok' => true, 'redirect' => !empty($r['twofa']) ? '/admin/login.php?step=admin_otp' : self::homeFor($a, 'admin')];
    }

    private static function homeFor(array $a, string $mode): string
    {
        if (in_array($mode, ['counter', 'admin'], true) && (string) ($a['role'] ?? '') === 'counter') {
            return Auth::sellUrl() === '/admin/smartbook.php' ? '/admin/smartbook.php?mode=counter' : Auth::sellUrl();
        }
        return Auth::homeUrl($a);
    }

    /* =================================================================
     *  Change (own, optional) and reset (office)
     * ================================================================= */

    /** The account changed its own password: FirstName@2026 stops opening it. */
    public static function markChanged(int $adminId): void
    {
        if ($adminId > 0 && self::hasCol('admins', 'pw_is_default')) {
            Database::run('UPDATE admins SET pw_is_default = 0 WHERE id = :i', ['i' => $adminId]);
        }
    }

    /** Office reset: back to FirstName@2026 (the old own password stops working). */
    public static function resetAdmin(int $adminId, int $by): string
    {
        $a = Database::fetch('SELECT id, full_name, role FROM admins WHERE id = :i', ['i' => $adminId]);
        if ($a === null) {
            throw new RuntimeException('Account not found.');
        }
        if ((string) $a['role'] === 'superadmin') {
            throw new RuntimeException('मालिकको खाता रिसेट हुँदैन · The superadmin account keeps its own password.');
        }
        $def = self::defaultFor((string) $a['full_name']);
        if ($def === '') {
            throw new RuntimeException('पूरा नाम छैन · This account has no name to make the password from.');
        }
        $set = ['password_hash' => Security::hashPassword($def), 'failed_logins' => 0, 'locked_until' => null];
        if (self::hasCol('admins', 'pw_is_default')) {
            $set['pw_is_default'] = 1;
        }
        if (self::hasCol('admins', 'must_change_pw')) {
            $set['must_change_pw'] = 0;
        }
        Database::update('admins', $set, 'id = :i', ['i' => $adminId]);
        Auth::passwordChanged($adminId, $by);   // signs the old sessions out
        if (self::hasCol('admins', 'pw_is_default')) {   // passwordChanged() must not undo the default flag
            Database::run('UPDATE admins SET pw_is_default = 1 WHERE id = :i', ['i' => $adminId]);
        }
        Logger::audit('admin.password_reset_default', 'admin', (string) $adminId, null, null, 'reset to FirstName@' . self::YEAR . ' by #' . $by);
        return $def;
    }

    public static function resetDriver(int $driverId, int $by): string
    {
        $d = Database::fetch('SELECT id, full_name FROM drivers WHERE id = :i', ['i' => $driverId]);
        if ($d === null) {
            throw new RuntimeException('Driver not found.');
        }
        $def = self::defaultFor((string) $d['full_name']);
        if ($def === '') {
            throw new RuntimeException('पूरा नाम छैन · No name to make the password from.');
        }
        require_once __DIR__ . '/driverauth.php';
        DriverAuth::setPin($driverId, '');   // clears the PIN and signs every phone of this person out
        if (self::hasCol('drivers', 'pw_is_default')) {
            Database::run('UPDATE drivers SET pw_is_default = 1 WHERE id = :i', ['i' => $driverId]);
        }
        Logger::audit('driver.password_reset_default', 'driver', (string) $driverId, null, null, 'reset to FirstName@' . self::YEAR . ' by #' . $by);
        return $def;
    }
}
