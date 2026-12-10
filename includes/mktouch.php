<?php
/**
 * =====================================================================
 *  MkTouch — "one promo per person per day" across every marketing book
 *  (wc1 MK5, 2 Dec 2026).
 *
 *  Three senders keep three books and never looked at each other:
 *    - mk_recipients            AiSensy campaigns + the AI autopilot (campaigns.php)
 *    - wa_marketing_recipients  Meta-direct campaigns (wamarketing.php)
 *    - promo_push_log           offer push (promopush.php, new)
 *  A person could get an autopilot WhatsApp, a Meta campaign and a push the
 *  same day. MkTouch reads all three and answers "already had a promo today?"
 *  Rows still WAITING in a live queue count too: the autopilot plans first
 *  (mk_auto_hour) and the push sender runs after it, so a person queued for
 *  WhatsApp gets no push that day.
 *
 *  Only marketing books are read. Ticket / trip / payment messages are never
 *  counted and never blocked. Read-only except note() (the push log).
 *  The push sender always asks MkTouch. The WhatsApp senders do NOT yet:
 *  their hooks (mkautopilot $recent block, wamarketing work()) are not wired,
 *  so mk_touch_guard_on does nothing today. Whoever wires them flips
 *  WA_HOOKS_WIRED to true; until then admin/festivals.php shows the switch
 *  as "not active yet" and never claims WhatsApp is guarded.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class MkTouch
{
    /** True only once the WhatsApp senders read mk_touch_guard_on (see header). */
    public const WA_HOOKS_WIRED = false;

    private function __construct() {}

    /** True when $t exists in this database (cached per request). */
    private static function tableHere(string $t): bool
    {
        static $seen = [];
        if (!array_key_exists($t, $seen)) {
            try {
                $seen[$t] = Database::exists(
                    'SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t LIMIT 1',
                    ['t' => $t]
                );
            } catch (Throwable $e) {
                $seen[$t] = false;
            }
        }
        return $seen[$t];
    }

    public static function on(): bool
    {
        return Settings::getBool('mk_touch_guard_on', false);
    }

    /** Last 10 digits of any phone form (91.., 977.., +91 ..), '' when shorter. */
    public static function phone10(string $raw): string
    {
        $d = (string) preg_replace('/\D/', '', $raw);
        return strlen($d) >= 10 ? substr($d, -10) : '';
    }

    /**
     * Everyone touched by a promo on $day (default today), as a lookup set.
     * Keys: 'k' . phone10 (the same key MkAutopilot's $recent uses, so it can be
     * merged with +=) and 'e' . endpoint_hash for push rows. A missing table is
     * skipped (that book is simply empty on this server).
     *
     * @return array<string,true>
     */
    public static function touchedSet(?string $day = null): array
    {
        $day = $day !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? $day : date('Y-m-d');
        $from = $day . ' 00:00:00';
        $to = date('Y-m-d', strtotime($day . ' +1 day')) . ' 00:00:00';
        $isToday = $day === date('Y-m-d');
        $set = [];
        $add = static function (string $raw) use (&$set): void {
            $p = self::phone10($raw);
            if ($p !== '') {
                $set['k' . $p] = true;
            }
        };

        // AiSensy / autopilot: sent that day; or still queued in a live automatic campaign
        // (a one-tap wa_manual list waits for a person and is not a send).
        try {
            $sql = "SELECT DISTINCT r.phone FROM mk_recipients r
                     WHERE r.state IN ('sent','delivered','read') AND r.sent_at >= :f AND r.sent_at < :t";
            foreach (Database::fetchAll($sql, ['f' => $from, 't' => $to]) as $r) {
                $add((string) $r['phone']);
            }
            if ($isToday) {
                foreach (Database::fetchAll(
                    "SELECT DISTINCT r.phone FROM mk_recipients r JOIN mk_campaigns c ON c.id = r.campaign_id
                      WHERE r.state IN ('queued','sending') AND c.channel <> 'wa_manual' AND c.status IN ('scheduled','running')"
                ) as $r) {
                    $add((string) $r['phone']);
                }
            }
        } catch (Throwable $e) {
            // campaigns not installed here
        }

        // Meta-direct marketing: attempted that day; or waiting in a confirmed (queued) campaign.
        // fx10: the table is optional (not installed on live) - skip quietly instead of
        // writing a whatsapp.ERROR line on every send.
        try {
            if (!self::tableHere('wa_marketing_recipients')) {
                throw new RuntimeException('not installed');
            }
            foreach (Database::fetchAll(
                'SELECT DISTINCT phone FROM wa_marketing_recipients WHERE attempted_at >= :f AND attempted_at < :t',
                ['f' => $from, 't' => $to]
            ) as $r) {
                $add((string) $r['phone']);
            }
            if ($isToday) {
                foreach (Database::fetchAll(
                    "SELECT DISTINCT r.phone FROM wa_marketing_recipients r JOIN wa_marketing_campaigns c ON c.id = r.campaign_id
                      WHERE r.state IN ('queued','sending') AND c.state = 'queued'"
                ) as $r) {
                    $add((string) $r['phone']);
                }
            }
        } catch (Throwable $e) {
            // Meta marketing not installed here
        }

        // Offer push (only rows that went out; a failed send touched nobody).
        try {
            foreach (Database::fetchAll(
                "SELECT endpoint_hash, phone10 FROM promo_push_log WHERE state = 'sent' AND sent_at >= :f AND sent_at < :t",
                ['f' => $from, 't' => $to]
            ) as $r) {
                $set['e' . trim((string) $r['endpoint_hash'])] = true;
                if ((string) ($r['phone10'] ?? '') !== '') {
                    $add((string) $r['phone10']);
                }
            }
        } catch (Throwable $e) {
            // promo_push_log not installed here
        }
        return $set;
    }

    /**
     * One person: a 10-digit phone (any form with 10+ digits) or a push
     * endpoint_hash (hex). Bulk callers should use touchedSet() once.
     */
    public static function touchedToday(string $who, ?string $day = null): bool
    {
        $who = trim($who);
        if ($who === '') {
            return false;
        }
        $set = self::touchedSet($day);
        if (preg_match('/^[0-9a-f]{32,64}$/i', $who) === 1 && !ctype_digit($who)) {
            return isset($set['e' . $who]);
        }
        $p = self::phone10($who);
        return $p !== '' && isset($set['k' . $p]);
    }

    /** Is a person (phone and/or endpoint) in a set from touchedSet()? */
    public static function inSet(array $set, string $phone10, string $endpointHash = ''): bool
    {
        $p = self::phone10($phone10);
        return ($p !== '' && isset($set['k' . $p])) || ($endpointHash !== '' && isset($set['e' . trim($endpointHash)]));
    }

    /** Write one offer-push row (promo_push_log). Never throws. */
    public static function note(string $endpointHash, ?string $phone10, ?int $promoId, bool $ok = true, ?int $http = null): void
    {
        try {
            $p = $phone10 !== null ? self::phone10($phone10) : '';
            Database::insert('promo_push_log', [
                'endpoint_hash' => mb_substr(trim($endpointHash), 0, 64),
                'phone10' => $p !== '' ? $p : null,
                'promo_id' => $promoId !== null && $promoId > 0 ? $promoId : null,
                'channel' => 'push',
                'state' => $ok ? 'sent' : 'failed',
                'http' => $http !== null && $http > 0 ? $http : null,
                'sent_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            Logger::exception($e, 'marketing');
        }
    }
}
