<?php
/**
 * =====================================================================
 *  FriendRef — customer refer-a-friend (wc1 MK3, 2 Dec 2026).
 *
 *  Owner (1 Dec, Nepali): "sathi lai bolaune link - inaam chahi ma aafai
 *  hatai dinchhu, app le paisa nachalos."
 *
 *  A verified customer gets ONE share code ('F' + 6 letters) and a
 *  WhatsApp link <site>/?fr=CODE&src=fr. A friend who opens it, signs in
 *  with the WhatsApp code and is NEW (no booking older than 3 days) is
 *  recorded as a claim:
 *
 *     pending → due           only when the friend's first confirmed
 *                             booking (not cancelled, not refunded) has
 *                             travelled (evaluate(), run by the office page)
 *     pending|due → rejected  a person, with a reason
 *     due → paid_by_hand      a person, who + when + note (the reward is
 *                             given by hand - the app never moves money)
 *
 *  This is NOT the agent referral: ?ref= / referralCode stay the agent's
 *  sale attribution (api/book.php, 03-accounts.js). Nothing here writes
 *  commissions, the agent wallet, loyalty points, coupons or bookings.
 *  Monthly cap: friend_ref_max_month claims per code.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class FriendRef
{
    /** No 0/O, 1/I/L, 2/Z, 5/S, 8/B: read aloud and typed on cheap keyboards. */
    public const ALPHA = 'ACDEFGHJKMNPQRTUVWXY34679';
    public const STATES = ['pending', 'due', 'rejected', 'paid_by_hand'];
    /** A friend who booked just before signing in is still new. */
    public const NEW_GRACE_DAYS = 3;

    /** Same 10 digits on both sides of every phone comparison. */
    private const PHONE_SQL = "RIGHT(REGEXP_REPLACE(b.contact_phone, '[^0-9]', ''), 10)";

    private function __construct() {}

    public static function on(): bool
    {
        return Settings::getBool('friend_ref_on', false);
    }

    public static function phone10(string $raw): string
    {
        $d = substr(preg_replace('/\D/', '', $raw) ?? '', -10);
        return strlen($d) === 10 ? $d : '';
    }

    /** 'F' + 6 from ALPHA, or '' for anything else. */
    public static function normCode(string $raw): string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? '');
        return preg_match('/^F[' . self::ALPHA . ']{6}$/', $c) === 1 ? $c : '';
    }

    /** This mobile's own share code (made on first ask). */
    public static function codeFor(string $phone10): string
    {
        $p = self::phone10($phone10);
        if ($p === '') {
            throw new InvalidArgumentException('bad phone');
        }
        $have = Database::scalar('SELECT code FROM friend_refs WHERE owner_phone10 = :p', ['p' => $p]);
        if (is_string($have) && $have !== '') {
            return $have;
        }
        for ($i = 0; $i < 8; $i++) {
            $code = 'F';
            for ($j = 0; $j < 6; $j++) {
                $code .= self::ALPHA[random_int(0, strlen(self::ALPHA) - 1)];
            }
            if (Database::insertIgnore('friend_refs', ['owner_phone10' => $p, 'code' => $code]) > 0) {
                return $code;
            }
            // Lost a race for this phone, or the code was taken: read again / retry.
            $have = Database::scalar('SELECT code FROM friend_refs WHERE owner_phone10 = :p', ['p' => $p]);
            if (is_string($have) && $have !== '') {
                return $have;
            }
        }
        throw new RuntimeException('Could not make a share code, please try again.');
    }

    public static function link(string $code): string
    {
        return appUrl('/?fr=' . rawurlencode($code) . '&src=fr');
    }

    /** The WhatsApp share sentence, Nepali first; no reward promise in it. */
    public static function shareText(string $code, string $lang = 'ne'): string
    {
        $l = self::link($code);
        return match ($lang) {
            'hi'    => 'मैं S Hari Global की बस से गुजरात ⇄ नेपाल यात्रा करता/करती हूँ — टिकट ऑनलाइन आसानी से। आप भी देखिए: ' . $l,
            'en'    => 'I travel Gujarat ⇄ Nepal with S Hari Global bus — easy online tickets. Have a look: ' . $l,
            default => 'म S Hari Global को बसमा गुजरात ⇄ नेपाल यात्रा गर्छु — टिकट अनलाइन सजिलै। तपाईं पनि हेर्नुहोस्: ' . $l,
        };
    }

    /**
     * Record a friend. Returns ['ok'=>bool, 'why'=>code, 'msg'=>Nepali-first].
     * why: off | bad_code | self | already | not_new | cap | ok
     *
     * @return array{ok:bool, why:string, msg:string}
     */
    public static function claim(string $rawCode, string $friendPhone, ?string $now = null): array
    {
        $no = static fn (string $why, string $msg): array => ['ok' => false, 'why' => $why, 'msg' => $msg];
        if (!self::on()) {
            return $no('off', 'अहिले बन्द छ · not running now');
        }
        $code   = self::normCode($rawCode);
        $friend = self::phone10($friendPhone);
        $owner  = $code !== '' ? Database::scalar('SELECT owner_phone10 FROM friend_refs WHERE code = :c', ['c' => $code]) : null;
        if ($code === '' || !is_string($owner) || $friend === '') {
            return $no('bad_code', 'यो साथी-कोड मिलेन · this friend code is not valid');
        }
        if ($owner === $friend) {
            return $no('self', 'आफ्नै कोड आफैंले प्रयोग गर्न मिल्दैन · you cannot use your own code');
        }
        if (Database::exists('SELECT 1 FROM friend_ref_claims WHERE friend_phone10 = :p', ['p' => $friend])) {
            return $no('already', 'तपाईंको नम्बर पहिले नै दर्ता छ · this number is already recorded');
        }
        $now = $now ?? date('Y-m-d H:i:s');
        $graceFrom = date('Y-m-d H:i:s', strtotime($now) - self::NEW_GRACE_DAYS * 86400);
        $old = (int) Database::scalar(
            'SELECT COUNT(*) FROM bookings b
              WHERE ' . self::PHONE_SQL . " = :p AND b.status NOT IN ('rejected', 'expired') AND b.created_at < :g",
            ['p' => $friend, 'g' => $graceFrom], 0
        );
        if ($old > 0) {
            return $no('not_new', 'तपाईं पहिले नै हाम्रो यात्री हुनुहुन्छ — धन्यवाद! · you have travelled with us before');
        }
        $cap = max(0, Settings::getInt('friend_ref_max_month', 10));
        $month = (int) Database::scalar(
            'SELECT COUNT(*) FROM friend_ref_claims WHERE code = :c AND claimed_at >= :m',
            ['c' => $code, 'm' => substr($now, 0, 7) . '-01 00:00:00'], 0
        );
        if ($month >= $cap) {
            return $no('cap', 'यो कोड यो महिना पूरा भयो · this code is full for this month');
        }
        $id = Database::insertIgnore('friend_ref_claims', [
            'code' => $code, 'friend_phone10' => $friend, 'claimed_at' => $now, 'state' => 'pending',
        ]);
        if ($id === 0) {
            return $no('already', 'तपाईंको नम्बर पहिले नै दर्ता छ · this number is already recorded');
        }
        return ['ok' => true, 'why' => 'ok', 'msg' => 'स्वागत छ! साथीको निम्तो दर्ता भयो · welcome, your friend\'s invite is recorded'];
    }

    /**
     * pending → due when the friend's first confirmed, unrefunded booking
     * (made from 3 days before the claim on) has travelled. Read-only on
     * bookings. Returns how many moved.
     */
    public static function evaluate(?string $today = null): int
    {
        $today = $today ?? todayISO();
        $moved = 0;
        $rows = Database::fetchAll("SELECT id, friend_phone10, claimed_at FROM friend_ref_claims WHERE state = 'pending' ORDER BY id LIMIT 500");
        foreach ($rows as $c) {
            $from = date('Y-m-d H:i:s', strtotime((string) $c['claimed_at']) - self::NEW_GRACE_DAYS * 86400);
            $b = Database::fetch(
                'SELECT b.id, MAX(bl.travel_date) AS last_day
                   FROM bookings b JOIN booking_legs bl ON bl.booking_id = b.id
                  WHERE ' . self::PHONE_SQL . " = :p AND b.created_at >= :f
                    AND b.status IN ('confirmed', 'completed')
                    AND COALESCE(b.refund_status, 'none') IN ('none', 'denied')
                    AND b.cancelled_at IS NULL
                  GROUP BY b.id
                  ORDER BY MIN(b.created_at), b.id LIMIT 1",
                ['p' => (string) $c['friend_phone10'], 'f' => $from]
            );
            if ($b === null) {
                continue;
            }
            if ((string) $b['last_day'] !== '' && (string) $b['last_day'] < $today) {
                $n = Database::run(
                    "UPDATE friend_ref_claims SET state = 'due', booking_id = :b, reason = :r WHERE id = :i AND state = 'pending'",
                    ['b' => (int) $b['id'], 'r' => 'पहिलो यात्रा पूरा · first trip travelled', 'i' => (int) $c['id']]
                );
                $moved += $n > 0 ? 1 : 0;
            } else {
                Database::run('UPDATE friend_ref_claims SET booking_id = :b WHERE id = :i AND booking_id IS NULL',
                    ['b' => (int) $b['id'], 'i' => (int) $c['id']]);
            }
        }
        return $moved;
    }

    /**
     * An office decision: 'reject' (pending|due) or 'paid' (due only, the
     * reward was given BY HAND). Only records who / when / note.
     */
    public static function decide(int $id, string $action, int $by, string $note): bool
    {
        $row = Database::fetch('SELECT * FROM friend_ref_claims WHERE id = :i', ['i' => $id]);
        if ($row === null) {
            return false;
        }
        $note = mb_substr(trim($note), 0, 200);
        if ($action === 'reject' && in_array($row['state'], ['pending', 'due'], true)) {
            $set = ['state' => 'rejected', 'reason' => $note !== '' ? $note : 'office said no'];
        } elseif ($action === 'paid' && $row['state'] === 'due') {
            $set = ['state' => 'paid_by_hand', 'paid_note' => $note];
        } else {
            return false;
        }
        $set['decided_by'] = $by > 0 ? $by : null;
        $set['decided_at'] = date('Y-m-d H:i:s');
        $n = Database::update('friend_ref_claims', $set, 'id = :id AND state = :st', ['id' => $id, 'st' => (string) $row['state']]);
        if ($n > 0) {
            Logger::audit('friend_ref.' . $action, 'friend_ref_claim', (string) $id,
                ['state' => (string) $row['state']], ['state' => $set['state'], 'note' => $note], 'Refer-a-friend decided by hand on admin/friend-refs.php');
        }
        return $n > 0;
    }

    /** The app card's words, one language (kept here so the phone carries no tables). */
    public static function ui(string $lang): array
    {
        return match ($lang) {
            'hi'    => ['t' => '🤝 दोस्तों को बुलाइए', 'p' => 'दोस्तों के लिए भी आसान यात्रा', 'n' => 'आपके बुलाए दोस्त: ', 'wa' => 'WhatsApp पर भेजें', 'share' => 'शेयर', 'copy' => 'लिंक कॉपी'],
            'en'    => ['t' => '🤝 Invite a friend', 'p' => 'An easy trip for your friends too', 'n' => 'Friends invited: ', 'wa' => 'Send on WhatsApp', 'share' => 'Share', 'copy' => 'Copy link'],
            default => ['t' => '🤝 साथीलाई बोलाउनुहोस्', 'p' => 'साथीलाई पनि सजिलो यात्रा', 'n' => 'तपाईंले बोलाएका साथी: ', 'wa' => 'WhatsApp मा पठाउनुहोस्', 'share' => 'सेयर', 'copy' => 'लिङ्क कपी'],
        };
    }

    /** @return array{pending:int, due:int, paid:int} for the customer's own card (counts only) */
    public static function counts(string $code): array
    {
        $out = ['pending' => 0, 'due' => 0, 'paid' => 0];
        foreach (Database::fetchAll('SELECT state, COUNT(*) n FROM friend_ref_claims WHERE code = :c GROUP BY state', ['c' => $code]) as $r) {
            $k = $r['state'] === 'paid_by_hand' ? 'paid' : (string) $r['state'];
            if (isset($out[$k])) {
                $out[$k] = (int) $r['n'];
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> the office list */
    public static function claims(string $state = ''): array
    {
        $where = in_array($state, self::STATES, true) ? 'WHERE c.state = :s' : '';
        return Database::fetchAll(
            'SELECT c.*, r.owner_phone10, b.pnr
               FROM friend_ref_claims c
               LEFT JOIN friend_refs r ON r.code = c.code
               LEFT JOIN bookings b ON b.id = c.booking_id
             ' . $where . '
              ORDER BY FIELD(c.state, \'due\', \'pending\', \'paid_by_hand\', \'rejected\'), c.claimed_at DESC LIMIT 300',
            $where !== '' ? ['s' => $state] : []
        );
    }
}
