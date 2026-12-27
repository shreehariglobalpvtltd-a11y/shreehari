<?php
/**
 * includes/deskpin.php - one PIN per counter for the ticket POS (pe1, 28 Dec 2026, owner: "counter mode lai PIN number,
 * agent lai user ID ra password").
 *
 * The PIN belongs to the counter's own login (role counter, linked to that counter): what it sells, sees and is audited as stays
 * that login's. Only the superadmin sets it (admin/counter-pins.php); only its hash is stored (QuickUnlock::set). Five wrong
 * tries lock it for 15 minutes (QuickUnlock::match), and a counter's name has its own budget on top.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/counterdesk.php';
require_once __DIR__ . '/quickunlock.php';
require_once __DIR__ . '/codelogin.php';
require_once __DIR__ . '/agentwallet.php';
require_once __DIR__ . '/loginlog.php';

final class DeskPin
{
    /** The login a counter's PIN opens: active, linked to it, no password change waiting. One with a PIN first. */
    public static function clerk(string $code): ?array
    {
        $d = CounterDesk::get($code);
        if ($d === null || (int) $d['is_active'] !== 1) {
            return null;
        }
        return Database::fetch(
            "SELECT a.* FROM admins a JOIN admin_profiles p ON p.admin_id = a.id
              WHERE a.role = 'counter' AND a.is_active = 1 AND a.must_change_pw = 0 AND p.counter_code = :c
              ORDER BY (COALESCE(a.pin_hash, '') <> '') DESC, a.id LIMIT 1", ['c' => (string) $d['code']]);
    }

    /** @return array{created: bool, username: string} */
    public static function set(string $code, string $pin, int $by): array
    {
        $d = CounterDesk::get($code);
        if ($d === null || (int) $d['is_active'] !== 1) {
            throw new RuntimeException('काउन्टर भेटिएन वा बन्द छ · Unknown or closed counter.');
        }
        if (($why = CodeLogin::newProblem('pin', $pin)) !== null) {
            throw new RuntimeException($why);
        }
        return Database::transaction(static function () use ($d, $pin, $by): array {
            $a   = self::clerk((string) $d['code']);
            $new = $a === null;
            if ($new) {
                $base = 'counter-' . strtolower((string) $d['code']);
                $name = $base;
                for ($i = 2; Database::exists('SELECT 1 FROM admins WHERE username = :u', ['u' => $name]); $i++) {
                    $name = $base . '-' . $i;
                }
                $id = (int) Database::insert('admins', [
                    'username' => $name, 'password_hash' => Security::hashPassword(bin2hex(random_bytes(16))),
                    'full_name' => trim((string) (preg_split('/\s+[\x{2014}\x{2013}-]\s+/u', (string) $d['name'])[0] ?? $d['name'])) . ' Counter',
                    'role' => 'counter', 'is_active' => 1, 'must_change_pw' => 0,
                ]);
                AgentWallet::saveProfile($id, ['counter_code' => (string) $d['code'], 'counter_name' => (string) $d['name']]);
                Logger::audit('staff.create', 'admin', $name, null, ['role' => 'counter', 'counter' => (string) $d['code'], 'by' => $by], 'counter login made with its PIN');
                $a = ['id' => $id, 'username' => $name];
            }
            QuickUnlock::set((int) $a['id'], 'pin', $pin);
            Logger::audit('counter.pin_set', 'counter_location', (string) $d['code'], null, ['login' => (string) $a['username'], 'by' => $by], 'counter PIN set');
            return ['created' => $new, 'username' => (string) $a['username']];
        });
    }

    /** @return array{ok: bool, error?: string} */
    public static function open(string $code, string $pin): array
    {
        $no   = ['ok' => false, 'error' => 'काउन्टर वा PIN मिलेन · Counter or PIN did not match.'];
        $code = (string) (CounterDesk::get($code)['code'] ?? '');
        if ($code === '' || !Security::rateLimit('pos_door', 'C:' . $code, 12, 900, 900)) {
            return $code === '' ? $no : ['ok' => false, 'error' => 'धेरै पटक गलत भयो — १५ मिनेटपछि · Too many tries, wait 15 minutes.'];
        }
        $a = self::clerk($code);
        if ($a === null || (string) ($a['pin_hash'] ?? '') === '') {
            return ['ok' => false, 'error' => 'यो काउन्टरको PIN राखिएको छैन — एडमिनलाई भन्नुहोस् · No PIN for this counter yet, ask the admin.'];
        }
        $m = QuickUnlock::match([(int) $a['id']], 'pin', $pin);
        if (!$m['ok']) {
            LoginLog::record('pos ' . $code, 'bad_password', (int) $a['id'], 'pin');
            return ['ok' => false, 'error' => QuickUnlock::lockedUntil((int) $a['id']) > 0 ? 'धेरै पटक गलत भयो — १५ मिनेटपछि · Too many tries, wait 15 minutes.' : $no['error']];
        }
        $r = Auth::openAfterQuick($m['admin'], 'pin');
        if (!empty($r['twofa']) || !empty($r['devices'])) {
            return ['ok' => false, 'full' => true, 'error' => 'यो login लाई अर्को जाँच चाहिन्छ — "पूरा login" बाट खोल्नुहोस् · Use the full sign-in.'];
        }
        return ['ok' => true];
    }
}
