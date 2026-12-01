<?php
/**
 * =====================================================================
 *  PromoPush — offer push to phones that asked for offers (wc1 MK6, 2 Dec 2026).
 *
 *  Free channel, so the rules are about respect, not money:
 *    - ONLY endpoints in promo_push_optin with state 'opted_in' (the customer's
 *      own tap, separate from trip alerts), joined to an active
 *      push_subscriptions row. A trip-alert subscription alone never gets one.
 *    - one promo item a day: today's promo_items row with push_ok = 1, for
 *      every country ('all'), active dates covering today. A festival-linked
 *      item goes only when that festival's date is VERIFIED (Festivals).
 *      Text with a discount word needs a coupon that is running today.
 *    - window promo_push_from (10) to promo_push_to (19) IST, and not before
 *      mk_auto_hour + 1, so the WhatsApp autopilot has planned first.
 *    - MkTouch: nobody who had any promo today (WhatsApp books or push);
 *      nobody pushed in the last promo_push_gap_days (3); never the same
 *      item twice to one phone; one device per mobile number.
 *    - promo_push_daily_cap (200) a day; silent, urgency low, TTL 12 h,
 *      topic 'shgpromo' so a newer offer replaces an undelivered older one.
 *
 *  promo_push_on = 0 (default) -> run() sends nothing. preview() always works
 *  (counts only) so the office sees the reach before switching it on.
 *  Tables promo_items / promo_push_optin come from the offers builder (MK2/MK4).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/mktouch.php';
require_once __DIR__ . '/festivals.php';

final class PromoPush
{
    public const TTL   = 43200;
    public const TOPIC = 'shgpromo';
    public const TAG   = 'shg-promo';
    /** Most sends in one cron run (the cron comes every 10 minutes through the window). */
    private const PER_RUN = 80;
    /** Stop starting new sends after this many seconds of one run. */
    private const RUN_SECONDS = 240;

    /** Tests replace the network: fn(array $sub, array $payload, int $ttl, string $urgency, string $topic): array{ok,http,error}. */
    public static ?Closure $sendHook = null;

    private function __construct() {}

    public static function on(): bool
    {
        return Settings::getBool('promo_push_on', false);
    }

    /** All four tables exist. */
    public static function ready(): bool
    {
        try {
            return (int) Database::scalar(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME IN ('promo_items','promo_push_optin','promo_push_log','push_subscriptions')",
                [], 0
            ) === 4;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** @return array{from:int,to:int,after:int,cap:int,gap:int} */
    public static function limits(): array
    {
        $from = max(0, min(23, Settings::getInt('promo_push_from', 10)));
        $to = max($from + 1, min(24, Settings::getInt('promo_push_to', 19)));
        $after = Settings::getString('mk_auto_mode', 'off') !== 'off' ? max(0, min(23, Settings::getInt('mk_auto_hour', 10))) + 1 : 0;
        return ['from' => $from, 'to' => $to, 'after' => $after,
                'cap' => max(0, min(5000, Settings::getInt('promo_push_daily_cap', 200))),
                'gap' => max(1, min(60, Settings::getInt('promo_push_gap_days', 3)))];
    }

    /** '' when a push may go out now, else the reason. */
    public static function outsideWindow(?int $now = null): string
    {
        $h = (int) date('G', $now ?? time());
        $l = self::limits();
        if ($h < $l['from'] || $h >= $l['to']) {
            return 'outside ' . $l['from'] . ':00-' . $l['to'] . ':00';
        }
        if ($h < $l['after']) {
            return 'before ' . $l['after'] . ':00 (WhatsApp autopilot plans first)';
        }
        return '';
    }

    /** A line that promises money off or scarcity: allowed only with a running coupon. */
    public static function claimsDiscount(string $text): bool
    {
        return preg_match('/%|₹|\brs\.?\s*\d|\bfree\b|\boff\b|discount|निःशुल्क|नि:शुल्क|मुफ्त|छुट|छूट|सिट\s*बाँकी|seats?\s*left|अन्तिम\s*मौका|last\s*chance/iu', $text) === 1;
    }

    private static function couponRunning(int $couponId, string $today): bool
    {
        try {
            return Database::exists(
                'SELECT id FROM coupons WHERE id = :i AND is_active = 1
                    AND (valid_from IS NULL OR valid_from <= :d1) AND (valid_until IS NULL OR valid_until >= :d2)
                    AND (usage_limit IS NULL OR used_count < usage_limit)',
                ['i' => $couponId, 'd1' => $today, 'd2' => $today]
            );
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Today's promo item for push, or null.
     *
     * @return array<string,mixed>|null
     */
    public static function promo(?string $today = null): ?array
    {
        $today = $today ?? date('Y-m-d');
        try {
            $rows = Database::fetchAll(
                "SELECT * FROM promo_items
                  WHERE is_active = 1 AND push_ok = 1 AND country = 'all'
                    AND start_date <= :d1 AND end_date >= :d2
                  ORDER BY sort, id",
                ['d1' => $today, 'd2' => $today]
            );
        } catch (Throwable $e) {
            return null;
        }
        foreach ($rows as $r) {
            if (trim((string) ($r['text_ne'] ?? '')) === '') {
                continue;
            }
            if ((int) ($r['festival_id'] ?? 0) > 0 && !Festivals::isVerified((int) $r['festival_id'])) {
                continue;   // a festival date the owner has not checked sends nothing
            }
            $all = (string) $r['text_ne'] . ' ' . (string) ($r['text_hi'] ?? '') . ' ' . (string) ($r['text_en'] ?? '');
            if (self::claimsDiscount($all) && !((int) ($r['coupon_id'] ?? 0) > 0 && self::couponRunning((int) $r['coupon_id'], $today))) {
                continue;   // no fake discount: the offer must be real today
            }
            return $r;
        }
        return null;
    }

    /**
     * Who would get today's push, after every rule. Counts are for the office.
     *
     * @return array{list: list<array<string,mixed>>, optedIn:int, removedWa:int, removedGap:int, removedSeen:int, removedDup:int}
     */
    public static function candidates(array $promo, ?string $today = null): array
    {
        $out = ['list' => [], 'optedIn' => 0, 'removedWa' => 0, 'removedGap' => 0, 'removedSeen' => 0, 'removedDup' => 0];
        $l = self::limits();
        $rows = Database::fetchAll(
            "SELECT s.id, s.endpoint, s.endpoint_hash, s.p256dh, s.auth, s.phone, s.lang, s.fail_count,
                    o.phone10 AS o_phone, o.lang AS o_lang
               FROM promo_push_optin o
               JOIN push_subscriptions s ON s.endpoint_hash = o.endpoint_hash
              WHERE o.state = 'opted_in' AND s.is_active = 1
              ORDER BY s.id DESC"
        );
        $out['optedIn'] = count($rows);

        // Pushed inside the gap (any item), and this item ever.
        $recent = [];
        foreach (Database::fetchAll(
            "SELECT endpoint_hash, phone10 FROM promo_push_log WHERE state = 'sent' AND sent_at > NOW() - INTERVAL " . $l['gap'] . ' DAY'
        ) as $r) {
            $recent['e' . trim((string) $r['endpoint_hash'])] = true;
            if ((string) ($r['phone10'] ?? '') !== '') {
                $recent['k' . $r['phone10']] = true;
            }
        }
        $seen = [];
        foreach (Database::fetchAll(
            "SELECT DISTINCT endpoint_hash FROM promo_push_log WHERE state = 'sent' AND promo_id = :p",
            ['p' => (int) $promo['id']]
        ) as $r) {
            $seen['e' . trim((string) $r['endpoint_hash'])] = true;
        }
        $touched = MkTouch::touchedSet($today);

        $phones = [];
        foreach ($rows as $r) {
            $hash = trim((string) $r['endpoint_hash']);
            $p = MkTouch::phone10((string) ($r['o_phone'] ?? ''));
            if ($p === '') {
                $p = MkTouch::phone10((string) ($r['phone'] ?? ''));
            }
            if (isset($seen['e' . $hash])) {
                $out['removedSeen']++;
                continue;
            }
            if (MkTouch::inSet($recent, $p, $hash)) {
                $out['removedGap']++;
                continue;
            }
            if (MkTouch::inSet($touched, $p, $hash)) {
                $out['removedWa']++;     // had a WhatsApp promo today (or is queued for one)
                continue;
            }
            if ($p !== '' && isset($phones[$p])) {
                $out['removedDup']++;    // one device per mobile number
                continue;
            }
            if ($p !== '') {
                $phones[$p] = true;
            }
            $r['phone10'] = $p;
            $out['list'][] = $r;
        }
        return $out;
    }

    public static function sentToday(): int
    {
        try {
            return (int) Database::scalar(
                "SELECT COUNT(*) FROM promo_push_log WHERE state = 'sent' AND sent_at >= :d",
                ['d' => date('Y-m-d') . ' 00:00:00'], 0
            );
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * The office's dry run: how many phones today's push would reach, and how
     * many were taken out because they had a WhatsApp promo today. Sends nothing.
     *
     * @return array{reach:int, removedWa:int, optedIn:int, removedGap:int, removedSeen:int, removedDup:int, cap:int, sentToday:int, promoId:int|null, promoText:string, on:bool, window:string, reason:string}
     */
    public static function preview(?string $today = null): array
    {
        $res = ['reach' => 0, 'removedWa' => 0, 'optedIn' => 0, 'removedGap' => 0, 'removedSeen' => 0, 'removedDup' => 0,
                'cap' => self::limits()['cap'], 'sentToday' => 0, 'promoId' => null, 'promoText' => '',
                'on' => self::on(), 'window' => self::outsideWindow(), 'reason' => ''];
        if (!self::ready()) {
            $res['reason'] = 'tables missing (promo_items / promo_push_optin / promo_push_log)';
            return $res;
        }
        $promo = self::promo($today);
        if ($promo === null) {
            $res['reason'] = 'no promo item for push today';
            return $res;
        }
        $c = self::candidates($promo, $today);
        $res['sentToday'] = self::sentToday();
        $left = max(0, $res['cap'] - $res['sentToday']);
        $res['reach'] = min($left, count($c['list']));
        foreach (['removedWa', 'optedIn', 'removedGap', 'removedSeen', 'removedDup'] as $k) {
            $res[$k] = $c[$k];
        }
        $res['promoId'] = (int) $promo['id'];
        $res['promoText'] = (string) $promo['text_ne'];
        return $res;
    }

    /** The push for one language (ne first; hi / en fall back to Nepali when blank). */
    public static function payload(array $promo, string $lang): array
    {
        $lang = in_array($lang, ['ne', 'hi', 'en'], true) ? $lang : 'ne';
        $text = trim((string) ($promo['text_' . $lang] ?? ''));
        if ($text === '') {
            $text = trim((string) $promo['text_ne']);
            $lang = 'ne';
        }
        $company = Settings::getString('company_name', defined('APP_NAME') ? APP_NAME : 'S Hari Global');
        $title = ['ne' => '🚌 ' . $company . ' · अफर', 'hi' => '🚌 ' . $company . ' · ऑफ़र', 'en' => '🚌 ' . $company . ' · Offer'][$lang];
        if ((string) ($promo['kind'] ?? '') === 'festival') {
            $title = ['ne' => '🪔 ' . $company . ' · शुभकामना', 'hi' => '🪔 ' . $company . ' · शुभकामनाएँ', 'en' => '🪔 ' . $company . ' · Greetings'][$lang];
        }
        $q = 'src=push';
        $dir = (string) ($promo['dir'] ?? '');
        if (in_array($dir, ['go', 'back'], true)) {
            $q .= '&dir=' . $dir;
        }
        $town = trim((string) ($promo['town'] ?? ''));
        if ($town !== '') {
            $q .= '&town=' . rawurlencode(mb_substr($town, 0, 60));
        }
        return ['title' => $title, 'body' => mb_substr($text, 0, 160), 'url' => '/?' . $q, 'tag' => self::TAG,
                'silent' => true, 'lang' => $lang, 'event' => 'promo'];
    }

    /**
     * The cron's one call. $dry = count only. Never throws.
     *
     * @return array<string,mixed>
     */
    public static function run(bool $dry = false, ?int $now = null): array
    {
        $res = ['sent' => 0, 'failed' => 0, 'skipped' => ''];
        try {
            if (!$dry && !self::on()) {
                $res['skipped'] = 'promo_push_on is off';
                return $res;
            }
            if (!self::ready()) {
                $res['skipped'] = 'tables missing';
                return $res;
            }
            $why = self::outsideWindow($now);
            if ($why !== '') {
                $res['skipped'] = $why;
                return $res;
            }
            if (!$dry && self::$sendHook === null) {
                require_once __DIR__ . '/webpush.php';
                if (!WebPush::enabled()) {
                    $res['skipped'] = 'push not enabled';
                    return $res;
                }
            }
            $promo = self::promo();
            if ($promo === null) {
                $res['skipped'] = 'no promo item for push today';
                return $res;
            }
            $left = max(0, self::limits()['cap'] - self::sentToday());
            if ($left === 0) {
                $res['skipped'] = 'daily cap reached';
                return $res;
            }
            if (!$dry && (int) Database::scalar("SELECT GET_LOCK('shg_promo_push', 0)", [], 0) !== 1) {
                $res['skipped'] = 'another run is sending';
                return $res;
            }
            try {
                $c = self::candidates($promo);
                $res += ['promo' => (int) $promo['id'], 'removedWa' => $c['removedWa'], 'removedGap' => $c['removedGap']];
                $list = array_slice($c['list'], 0, min($left, self::PER_RUN));
                if ($dry) {
                    $res['would_send'] = count($list);
                    return $res;
                }
                $t0 = microtime(true);
                foreach ($list as $sub) {
                    if (microtime(true) - $t0 > self::RUN_SECONDS) {
                        break;
                    }
                    $lang = (string) ($sub['o_lang'] ?? '') !== '' ? (string) $sub['o_lang'] : (string) ($sub['lang'] ?? 'ne');
                    $payload = self::payload($promo, $lang);
                    $r = self::$sendHook !== null
                        ? (self::$sendHook)($sub, $payload, self::TTL, 'low', self::TOPIC)
                        : WebPush::send($sub, $payload, self::TTL, 'low', self::TOPIC);
                    $ok = !empty($r['ok']);
                    MkTouch::note((string) $sub['endpoint_hash'], (string) ($sub['phone10'] ?? ''), (int) $promo['id'], $ok, (int) ($r['http'] ?? 0));
                    $ok ? $res['sent']++ : $res['failed']++;
                }
            } finally {
                if (!$dry) {
                    Database::scalar("SELECT RELEASE_LOCK('shg_promo_push')", [], 0);
                }
            }
        } catch (Throwable $e) {
            Logger::exception($e, 'marketing');
            $res['error'] = $e->getMessage();
        }
        return $res;
    }
}
