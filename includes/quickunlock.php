<?php
/**
 * =====================================================================
 *  includes/quickunlock.php — PIN and pattern quick unlock (1 Nov 2026).
 *
 *  Owner: "agent, staff portal ma Android / iPhone jastai pattern ra PIN le
 *  login hune — suru ma pattern, ani PIN, password, ID, forget — full
 *  flexible."
 *
 *  Any staff / agent / office account may ADD a 4-6 digit PIN and/or a 3x3
 *  pattern (Android style, nodes 0-8 read left to right, top to bottom) as a
 *  quick way through the one door. It is never the only way in: the password,
 *  the ID, the WhatsApp doors and "forgot password" stay exactly as they are,
 *  and a PIN / pattern lockout never locks the password.
 *
 *  Security:
 *    - only bcrypt hashes are stored (pin_hash / pattern_hash); a pattern is
 *      hashed as its canonical node string "0-1-2-5", never as a drawing;
 *    - IP budget (quick_unlock bucket) + per-account counter: MAX_FAILS wrong
 *      tries lock quick unlock for LOCK_MIN minutes;
 *    - the session opens through Auth::openAdminWithoutPassword(), so a
 *      switched-off / locked / 2FA account is refused and an office password
 *      reset still signs a PIN session out;
 *    - one generic "did not match" whatever is behind the box.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class QuickUnlock
{
    public const MAX_FAILS = 5;
    public const LOCK_MIN  = 15;
    public const KINDS     = ['pin', 'pattern'];

    private static ?bool $ready = null;

    private function __construct() {}

    /** The migration ran (the columns exist). */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'pattern_hash'",
                    [], 0) > 0;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Offered on the login page and the settings page. */
    public static function on(): bool
    {
        return self::ready() && Settings::getBool('quick_unlock_on', true);
    }

    /* =================================================================
     *  What may be set
     * ================================================================= */

    /** null = fine, else a user-safe reason. */
    public static function pinProblem(string $pin): ?string
    {
        if (preg_match('/^\d{4,6}$/', $pin) !== 1) {
            return 'PIN ४ देखि ६ अङ्कको हुनुपर्छ · The PIN must be 4 to 6 digits.';
        }
        if (count(array_unique(str_split($pin))) === 1
            || str_contains('0123456789', $pin) || str_contains('9876543210', $pin)) {
            return 'यो PIN धेरै सजिलो भयो (1111, 1234 जस्तो) · That PIN is too easy to guess (like 1111 or 1234).';
        }
        return null;
    }

    /**
     * A drawn pattern as its canonical "0-1-2-5" string, or null when it is
     * not a valid 3x3 path (a node outside 0-8, or a node used twice).
     */
    public static function canonicalPattern(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^[0-8](-[0-8])*$/', $raw) !== 1) {
            return null;
        }
        $nodes = explode('-', $raw);
        if (count($nodes) !== count(array_unique($nodes))) {
            return null;
        }
        return implode('-', $nodes);
    }

    /** null = fine, else a user-safe reason. */
    public static function patternProblem(string $raw): ?string
    {
        $p = self::canonicalPattern($raw);
        if ($p === null) {
            return 'Pattern मिलेन — फेरि कोर्नुहोस् · That pattern is not valid, please draw it again.';
        }
        if (count(explode('-', $p)) < 4) {
            return 'कम्तीमा ४ थोप्ला जोड्नुहोस् · Join at least 4 dots.';
        }
        return null;
    }

    /* =================================================================
     *  Set / remove (the account owner, after their password)
     * ================================================================= */

    /** @throws RuntimeException with a user-safe message */
    public static function set(int $adminId, string $kind, string $value): void
    {
        if (!self::ready()) {
            throw new RuntimeException('PIN / pattern is not switched on yet.');
        }
        if ($kind === 'pin') {
            if (($why = self::pinProblem($value)) !== null) {
                throw new RuntimeException($why);
            }
            $col = 'pin_hash';
        } elseif ($kind === 'pattern') {
            if (($why = self::patternProblem($value)) !== null) {
                throw new RuntimeException($why);
            }
            $value = (string) self::canonicalPattern($value);
            $col = 'pattern_hash';
        } else {
            throw new RuntimeException('Unknown unlock type.');
        }
        // 16 Nov 2026: a new PIN / pattern also ends the run of locks (the next lock starts at 15 min again)
        Database::query(
            "UPDATE admins SET {$col} = :h, unlock_failed = 0, unlock_locked_until = NULL" . (self::strikesReady() ? ', unlock_strikes = 0' : '') . ' WHERE id = :i',
            ['h' => Security::hashPassword($value), 'i' => $adminId]
        );
        if ($kind === 'pin' && self::pinLenReady()) {
            Database::query('UPDATE admins SET pin_len = :l WHERE id = :i', ['l' => strlen($value), 'i' => $adminId]);
        }
        Logger::audit('admin.unlock.set', 'admin', (string) $adminId, null, ['kind' => $kind], 'Quick unlock ' . $kind . ' set');
    }

    public static function remove(int $adminId, string $kind): void
    {
        if (!self::ready() || !in_array($kind, self::KINDS, true)) {
            return;
        }
        $col = $kind === 'pin' ? 'pin_hash' : 'pattern_hash';
        Database::query("UPDATE admins SET {$col} = NULL WHERE id = :i", ['i' => $adminId]);
        Logger::audit('admin.unlock.remove', 'admin', (string) $adminId, null, ['kind' => $kind], 'Quick unlock ' . $kind . ' removed');
    }

    /** @return array{pin: bool, pattern: bool} */
    public static function status(int $adminId): array
    {
        if (!self::ready()) {
            return ['pin' => false, 'pattern' => false];
        }
        $r = Database::fetch('SELECT pin_hash, pattern_hash FROM admins WHERE id = :i', ['i' => $adminId]) ?? [];
        return ['pin' => (string) ($r['pin_hash'] ?? '') !== '', 'pattern' => (string) ($r['pattern_hash'] ?? '') !== ''];
    }

    /* =================================================================
     *  Remembered phone (6 Nov 2026, owner: "login ma pattern ya PIN lai
     *  focus — tesle nai khulos, Android jasto; password tyo bigreko bela
     *  matra"). After any sign-in this browser remembers WHICH account it
     *  was (a signed cookie: id + expiry + HMAC, nothing secret in it). The
     *  next visit opens straight on that person's pattern / PIN — no ID to
     *  type. The PIN / pattern is still checked by match() with the same
     *  budget and lockout; the cookie alone opens nothing. "Not you?" and
     *  the password door stay one tap away.
     * ================================================================= */

    public const DEVICE_COOKIE = 'shg_qk';
    private const DEVICE_DAYS  = 180;

    private static function deviceSig(string $payload): string
    {
        $key = defined('APP_KEY') ? (string) APP_KEY : (defined('DB_PASS') ? 'shg-qk|' . DB_PASS : 'shg-qk');
        return substr(hash_hmac('sha256', 'qk|' . $payload, $key), 0, 32);
    }

    /** Remember the signed-in account on this browser (call after a successful sign-in). */
    public static function rememberDevice(int $adminId): void
    {
        if ($adminId <= 0 || headers_sent() || !self::on()) {
            return;
        }
        $payload = $adminId . '.' . (time() + self::DEVICE_DAYS * 86400);
        $secure  = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        setcookie(self::DEVICE_COOKIE, $payload . '.' . self::deviceSig($payload), [
            'expires' => time() + self::DEVICE_DAYS * 86400, 'path' => '/admin/',
            'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax',
        ]);
        self::savePeople(array_merge([$adminId], array_diff(self::peopleIds(), [$adminId])));   // bk1: one computer, several people
    }

    /* bk1 (1 Jan 2027, owner: "kei select garera PIN le matra kholne"): the people who already signed in on
       THIS browser, newest first. The sign-in page shows them as names to tap, then asks only the PIN.
       A signed cookie: ids + a stamp of each one's password, so a changed password asks the password once
       more here. It opens nothing by itself (match() keeps its tries and lock), and a browser nobody signed
       in on shows no names. Switch: login_people_pin_on (default 1). */
    public const PEOPLE_COOKIE = 'shg_qkl';
    private const PEOPLE_MAX   = 8;

    public static function peopleOn(): bool
    {
        return self::on() && Settings::getBool('login_people_pin_on', true);
    }

    private static function peopleStamp(int $id, string $passwordHash): string
    {
        return substr(self::deviceSig('p|' . $id . '|' . $passwordHash), 0, 10);
    }

    /** @return array<int, string> id => stamp, as signed in the cookie */
    private static function peopleCookie(): array
    {
        $raw = (string) ($_COOKIE[self::PEOPLE_COOKIE] ?? '');
        if (preg_match('/^((?:\d{1,10}_[a-f0-9]{10}-?){1,8})\.(\d{9,11})\.([a-f0-9]{32})$/', $raw, $m) !== 1
            || (int) $m[2] < time() || !hash_equals(self::deviceSig('l|' . $m[1] . '.' . $m[2]), $m[3])) {
            return [];
        }
        $out = [];
        foreach (explode('-', $m[1]) as $x) {
            [$id, $st] = explode('_', $x) + [1 => ''];
            $out[(int) $id] = $st;
        }
        return $out;
    }

    /** @return list<int> */
    private static function peopleIds(): array
    {
        return array_map(static fn(array $p): int => $p['id'], self::people());
    }

    /**
     * The names this browser may show, newest first.
     * @return list<array{id: int, name: string, username: string, role: string, pin: bool, len: int}>
     */
    public static function people(): array
    {
        $c = self::peopleOn() ? self::peopleCookie() : [];
        if ($c === []) {
            return [];
        }
        $rows = [];
        foreach (Database::fetchAll('SELECT id, full_name, username, role, password_hash, pin_hash FROM admins WHERE is_active = 1 AND id IN (' . implode(',', array_keys($c)) . ')') as $r) {
            $rows[(int) $r['id']] = $r;
        }
        $out = [];
        foreach ($c as $id => $st) {
            $r = $rows[$id] ?? null;
            if ($r !== null && hash_equals(self::peopleStamp($id, (string) $r['password_hash']), $st)) {
                $pin = (string) ($r['pin_hash'] ?? '') !== '';
                $out[] = ['id' => $id, 'name' => trim((string) $r['full_name']) ?: (string) $r['username'], 'username' => (string) $r['username'],
                    'role' => (string) $r['role'], 'pin' => $pin, 'len' => $pin ? self::pinLen($id) : 0];
            }
        }
        return $out;
    }

    /** @param array<int> $ids */
    private static function savePeople(array $ids): void
    {
        if (headers_sent() || !self::peopleOn()) {
            return;
        }
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids)))), 0, self::PEOPLE_MAX);
        $hash = $ids === [] ? [] : array_column(Database::fetchAll('SELECT id, password_hash FROM admins WHERE id IN (' . implode(',', $ids) . ')'), 'password_hash', 'id');
        $list = [];
        foreach ($ids as $id) {
            if (isset($hash[$id])) {
                $list[] = $id . '_' . self::peopleStamp($id, (string) $hash[$id]);
            }
        }
        $exp = $list === [] ? time() - 3600 : time() + self::DEVICE_DAYS * 86400;
        $p   = implode('-', $list) . '.' . $exp;
        $v   = $list === [] ? '' : $p . '.' . self::deviceSig('l|' . $p);
        $secure = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        setcookie(self::PEOPLE_COOKIE, $v, ['expires' => $exp, 'path' => '/admin/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE[self::PEOPLE_COOKIE] = $v;
    }

    /** Take one name off this browser's list. */
    public static function forgetPerson(int $adminId): void
    {
        self::savePeople(array_diff(self::peopleIds(), [$adminId]));
        if ((self::rememberedDevice()['id'] ?? 0) === $adminId) {
            self::forgetDevice();
        }
    }

    public static function forgetDevice(): void
    {
        if (!headers_sent()) {
            setcookie(self::DEVICE_COOKIE, '', ['expires' => time() - 3600, 'path' => '/admin/', 'httponly' => true, 'samesite' => 'Lax']);
        }
        unset($_COOKIE[self::DEVICE_COOKIE]);
    }

    /**
     * The remembered account when this browser has one AND it can open with a
     * PIN or pattern: ['id','name','pin','pattern'] — else null.
     *
     * @return array{id: int, name: string, pin: bool, pattern: bool}|null
     */
    public static function rememberedAccount(): ?array
    {
        $d = self::rememberedDevice();
        return ($d !== null && ($d['pin'] || $d['pattern'])) ? $d : null;
    }

    /**
     * 13 Nov 2026 (mg18, owner: "lock system full flexed — PIN / pattern nabhaye
     * password matra"): the account this browser remembers, WITH or without a
     * PIN / pattern. The lock screen opens for every remembered phone; one
     * without a PIN simply shows the password box. Only the signed cookie is
     * read — nothing typed — and the password is still checked by the one door.
     *
     * @return array{id: int, name: string, username: string, pin: bool, pattern: bool}|null
     */
    public static function rememberedDevice(): ?array
    {
        if (!self::on()) {
            return null;
        }
        $raw = (string) ($_COOKIE[self::DEVICE_COOKIE] ?? '');
        if (preg_match('/^(\d{1,10})\.(\d{9,11})\.([a-f0-9]{32})$/', $raw, $m) !== 1) {
            return null;
        }
        if ((int) $m[2] < time() || !hash_equals(self::deviceSig($m[1] . '.' . $m[2]), $m[3])) {
            return null;
        }
        $r = Database::fetch('SELECT id, full_name, username, phone, pin_hash, pattern_hash FROM admins WHERE id = :i AND is_active = 1', ['i' => (int) $m[1]]);
        if ($r === null) {
            return null;
        }
        $pin = (string) ($r['pin_hash'] ?? '') !== '';
        $pat = (string) ($r['pattern_hash'] ?? '') !== '';
        $name = trim((string) ($r['full_name'] ?? '')) ?: (string) $r['username'];
        return ['id' => (int) $r['id'], 'name' => $name, 'username' => (string) $r['username'], 'phone' => (string) ($r['phone'] ?? ''), 'pin' => $pin, 'pattern' => $pat];
    }

    /* =================================================================
     *  Security question (12 Nov 2026) — one per account, used only by
     *  admin/recover.php to replace a forgotten PIN on a remembered phone.
     * ================================================================= */

    /** key => the question as shown and stored. */
    public const SEC_QUESTIONS = [
        'mother' => 'आमाको नाम? · Your mother\'s name?',
        'school' => 'पहिलो स्कुलको नाम? · Name of your first school?',
        'place'  => 'जन्मेको गाउँ / सहर? · Village or town you were born in?',
        'dob'    => 'तपाईंको जन्म मिति? · Your date of birth?',
    ];

    /** 19 Nov 2026 (u7, owner: no name / DOB style factors): what a NEW setup may choose.
     *  'dob' stays in SEC_QUESTIONS so an answer saved before keeps working (recover.php, secCheck). */
    public const SEC_QUESTIONS_OFFERED = [
        'mother' => self::SEC_QUESTIONS['mother'],
        'school' => self::SEC_QUESTIONS['school'],
        'place'  => self::SEC_QUESTIONS['place'],
    ];

    private static ?bool $secReady = null;

    /** The 12 Nov 2026 migration ran (the columns exist). */
    public static function secReady(): bool
    {
        if (self::$secReady === null) {
            try {
                self::$secReady = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'sec_a_hash'",
                    [], 0) > 0;
            } catch (Throwable $e) {
                self::$secReady = false;
            }
        }
        return self::$secReady;
    }

    /** Lower case, letters and digits only — "Ram  Maya." equals "ram maya". */
    private static function secTidy(string $answer): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(trim($answer)));
    }

    /** null = fine, else a user-safe reason. */
    public static function secProblem(string $question, string $answer): ?string
    {
        if (trim($question) === '' || mb_strlen($question) > 160) {
            return 'सुरक्षा प्रश्न छान्नुहोस् वा लेख्नुहोस् · Choose or type a security question.';
        }
        if (mb_strlen(self::secTidy($answer)) < 3) {
            return 'उत्तर कम्तीमा ३ अक्षर / अङ्क · The answer needs at least 3 letters or digits.';
        }
        return null;
    }

    /** @throws RuntimeException with a user-safe message */
    public static function secSet(int $adminId, string $question, string $answer): void
    {
        if (!self::secReady()) {
            throw new RuntimeException('Security question is not switched on yet.');
        }
        if (($why = self::secProblem($question, $answer)) !== null) {
            throw new RuntimeException($why);
        }
        Database::query('UPDATE admins SET sec_q = :q, sec_a_hash = :h WHERE id = :i',
            ['q' => trim($question), 'h' => Security::hashPassword(self::secTidy($answer)), 'i' => $adminId]);
        Logger::audit('admin.unlock.secq', 'admin', (string) $adminId, null, null, 'Security question set');
    }

    /** The saved question, or '' when none. */
    public static function secQuestion(int $adminId): string
    {
        if (!self::secReady()) {
            return '';
        }
        $r = Database::fetch('SELECT sec_q, sec_a_hash FROM admins WHERE id = :i', ['i' => $adminId]) ?? [];
        return (string) ($r['sec_a_hash'] ?? '') !== '' ? (string) ($r['sec_q'] ?? '') : '';
    }

    public static function secCheck(int $adminId, string $answer): bool
    {
        if (!self::secReady()) {
            return false;
        }
        $h = (string) Database::scalar('SELECT sec_a_hash FROM admins WHERE id = :i AND is_active = 1', ['i' => $adminId], '');
        return $h !== '' && Security::verifyPassword(self::secTidy($answer), $h);
    }

    /* =================================================================
     *  Unlock
     * ================================================================= */

    /**
     * Check a PIN / pattern against the accounts the box points at (one ID,
     * or every active account on a mobile — "the PIN picks the ID", like the
     * password). Counts failures and locks. Does NOT open the session; the
     * caller passes the returned row to Auth::openAdminWithoutPassword().
     *
     * @param list<int> $adminIds
     * @return array{ok: bool, admin?: array<string,mixed>, error?: string}
     */
    public static function match(array $adminIds, string $kind, string $value): array
    {
        $no = ['ok' => false, 'error' => 'PIN / pattern मिलेन · PIN or pattern did not match.'];
        if (!self::on() || !in_array($kind, self::KINDS, true) || $adminIds === []) {
            return $no;
        }
        if (!Security::rateLimit('quick_unlock', Security::clientIp(), 20, 900, 900)) {
            return ['ok' => false, 'error' => 'धेरै पटक गलत भयो — १५ मिनेटपछि, वा पासवर्डले भित्र जानुहोस् · Too many tries: wait 15 minutes, or use your password.'];
        }
        if ($kind === 'pattern') {
            $value = (string) (self::canonicalPattern($value) ?? '');
        } elseif (preg_match('/^\d{4,6}$/', $value) !== 1) {
            $value = '';
        }
        if ($value === '') {
            return $no;
        }

        $col  = $kind === 'pin' ? 'pin_hash' : 'pattern_hash';
        $ids  = array_values(array_unique(array_map('intval', $adminIds)));
        $in   = implode(',', $ids);
        $rows = Database::fetchAll(
            "SELECT id, {$col} AS h, unlock_failed, unlock_locked_until FROM admins
              WHERE id IN ({$in}) AND is_active = 1 AND {$col} IS NOT NULL AND {$col} <> ''"
        );

        $hit = [];
        $tried = [];
        $locked = false;
        $hashOf = [];
        foreach ($rows as $r) {
            if (!empty($r['unlock_locked_until']) && strtotime((string) $r['unlock_locked_until']) > time()) {
                $locked = true;
                continue;
            }
            $tried[] = (int) $r['id'];
            if (Security::verifyPassword($value, (string) $r['h'])) {
                $hit[] = (int) $r['id'];
                $hashOf[(int) $r['id']] = (string) $r['h'];
            }
        }

        if (count($hit) === 1) {
            /* 16 Nov 2026: with the right value in hand, (a) a PIN set before 15 Nov learns its length
               (pin_len NULL drew 6 boxes + OK; now the lock screen opens by itself at 4 / 6 digits) and
               (b) an older cost-10 / 11 hash moves to Security::HASH_COST. Only the length is stored. */
            $sets = 'unlock_failed = 0, unlock_locked_until = NULL' . (self::strikesReady() ? ', unlock_strikes = 0' : '');
            $args = ['i' => $hit[0]];
            if ($kind === 'pin' && self::pinLenReady()) {
                $sets .= ', pin_len = :l';
                $args['l'] = strlen($value);
            }
            Database::query('UPDATE admins SET ' . $sets . ' WHERE id = :i', $args);
            if (Security::needsRehash($hashOf[$hit[0]])) {
                Database::query("UPDATE admins SET {$col} = :n WHERE id = :i AND {$col} = :o",
                    ['n' => Security::hashPassword($value), 'i' => $hit[0], 'o' => $hashOf[$hit[0]]]);
            }
            $admin = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $hit[0]]);
            return $admin !== null ? ['ok' => true, 'admin' => $admin] : $no;
        }
        if (count($hit) > 1) {
            // the same PIN on two IDs of one mobile: the PIN cannot pick — the ID can
            return ['ok' => false, 'error' => 'यो PIN एकभन्दा बढी ID मा छ — ID हालेर भित्र जानुहोस् · This PIN is on more than one ID: type the ID instead of the mobile.'];
        }

        foreach ($tried as $id) {
            self::countFail($id);
        }
        if ($locked && $tried === []) {
            return ['ok' => false, 'error' => 'PIN / pattern केही मिनेट बन्द छ — पासवर्डले भित्र जानुहोस् · PIN / pattern is paused for a few minutes: use your password.'];
        }
        return $no;
    }

    /* =================================================================
     *  15 Nov 2026 (code-first login): progressive cooldown. MAX_FAILS wrong
     *  tries lock quick unlock; every lock in a row lasts twice as long as
     *  the one before (15, 30, 60 ... capped at 24 h). A correct PIN /
     *  pattern sets the run back to 0. Before the migration (no
     *  unlock_strikes column) every lock is the old flat LOCK_MIN.
     * ================================================================= */

    public const LOCK_MAX_MIN = 1440;

    private static ?bool $pinLenReady = null;

    /** 15 Nov 2026: admins.pin_len exists (how many PIN boxes to draw). */
    public static function pinLenReady(): bool
    {
        if (self::$pinLenReady === null) {
            try {
                self::$pinLenReady = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'pin_len'",
                    [], 0) > 0;
            } catch (Throwable $e) {
                self::$pinLenReady = false;
            }
        }
        return self::$pinLenReady;
    }

    /** 4 or 6 when known (the lock screen then opens by itself, like a phone), else 0 (older PIN: OK button). */
    public static function pinLen(int $adminId): int
    {
        if ($adminId <= 0 || !self::pinLenReady()) {
            return 0;
        }
        $l = (int) Database::scalar('SELECT pin_len FROM admins WHERE id = :i AND pin_hash IS NOT NULL', ['i' => $adminId], 0);
        return in_array($l, [4, 6], true) ? $l : 0;
    }

    private static ?bool $strikesReady = null;

    public static function strikesReady(): bool
    {
        if (self::$strikesReady === null) {
            try {
                self::$strikesReady = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins' AND COLUMN_NAME = 'unlock_strikes'",
                    [], 0) > 0;
            } catch (Throwable $e) {
                self::$strikesReady = false;
            }
        }
        return self::$strikesReady;
    }

    /** Minutes the next lock lasts after $strikes earlier locks in a row. */
    public static function lockMinutes(int $strikes): int
    {
        return (int) min(self::LOCK_MAX_MIN, self::LOCK_MIN * (2 ** max(0, min(7, $strikes))));
    }

    /** One wrong PIN / pattern on this account (public: the code door counts its misses here too). */
    public static function countFail(int $adminId): void
    {
        $sk = self::strikesReady();
        $r = Database::fetch('SELECT unlock_failed' . ($sk ? ', unlock_strikes' : '') . ' FROM admins WHERE id = :i', ['i' => $adminId]);
        if ($r === null) {
            return;
        }
        $fails = (int) $r['unlock_failed'] + 1;
        if ($fails < self::MAX_FAILS) {
            Database::query('UPDATE admins SET unlock_failed = :f WHERE id = :i', ['f' => $fails, 'i' => $adminId]);
            return;
        }
        $strikes = $sk ? (int) $r['unlock_strikes'] : 0;
        $mins = self::lockMinutes($strikes);
        Database::query(
            'UPDATE admins SET unlock_failed = 0, unlock_locked_until = :u' . ($sk ? ', unlock_strikes = :s' : '') . ' WHERE id = :i',
            ['u' => date('Y-m-d H:i:s', time() + $mins * 60), 'i' => $adminId] + ($sk ? ['s' => $strikes + 1] : [])
        );
        Logger::audit('admin.unlock.locked', 'admin', (string) $adminId, null, ['minutes' => $mins, 'strike' => $strikes + 1],
            'PIN / pattern locked for ' . $mins . ' min after ' . self::MAX_FAILS . ' wrong tries');
    }

    /** The lock still running on this account, as a Unix time, or 0. */
    public static function lockedUntil(int $adminId): int
    {
        $u = (string) Database::scalar('SELECT unlock_locked_until FROM admins WHERE id = :i', ['i' => $adminId], '');
        $t = $u !== '' ? (int) strtotime($u) : 0;
        return $t > time() ? $t : 0;
    }
}
