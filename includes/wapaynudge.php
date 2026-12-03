<?php
/**
 * =====================================================================
 *  includes/wapaynudge.php — WaPayNudge: "payment due" reminder for an
 *  unpaid hold (waai1, 1 Dec 2026).
 *
 *  A web / app / WhatsApp booking left unpaid holds its seat for the
 *  owner's window (seat_hold_minutes, 15–30) and then frees itself
 *  (HoldRelease). Until now nobody told the passenger in between. tick()
 *  (cron/reminders.php) sends ONE friendly line per booking, about half way
 *  through the hold:
 *
 *      ⏳ PNR … — सिट HH:MM सम्म राखिएको छ। भुक्तानी: <pay.php link>
 *         तिरिसक्नुभयो भने screenshot / UTR यहीँ पठाउनुहोस्।
 *
 *  Rules
 *    - FREE only: inside the 24 h window (the person just booked or wrote);
 *      a closed window is skipped, never a paid template.
 *    - Never for a booking that already has a UTR or a screenshot (proof
 *      waiting), a COD / pay-at-boarding booking, a staff sale, or a hold
 *      with less than 3 minutes left.
 *    - It never marks anything paid. The pay page and the office do that.
 *    - Exactly once: kv_store ('wa_pay_nudge', booking id) is the claim.
 *
 *  Switch: wa_pay_nudge_on (default 0).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class WaPayNudge
{
    /** Tests: fn(string $intl, string $text, ?int $bookingId): bool */
    public static ?Closure $send = null;
    /** Tests: fn(string $intl): bool */
    public static ?Closure $windowOpen = null;

    public static function on(): bool
    {
        return Settings::getBool('wa_pay_nudge_on', false);
    }

    /** @return array{sent:int,skipped:int} */
    public static function tick(int $limit = 40): array
    {
        $out = ['sent' => 0, 'skipped' => 0];
        if (!self::on()) {
            return $out;
        }
        $after = max(2, min(20, Settings::getInt('wa_pay_nudge_after_min', 6)));
        try {
            $rows = Database::fetchAll(
                "SELECT b.id, b.pnr, b.contact_phone, b.contact_country_code, b.total_amount, b.currency, b.expires_at, b.source
                   FROM bookings b
                  WHERE b.status = 'pending'
                    AND b.is_cod = 0
                    AND b.source = 'web'
                    AND b.expires_at IS NOT NULL
                    AND b.expires_at > NOW() + INTERVAL 3 MINUTE
                    AND b.created_at <= NOW() - INTERVAL " . $after . " MINUTE
                    AND b.created_at >= NOW() - INTERVAL 1 DAY
                    AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND TRIM(COALESCE(p.utr_number, '')) <> '')
                    AND NOT EXISTS (SELECT 1 FROM payment_screenshots s WHERE s.booking_id = b.id)
                    AND NOT EXISTS (SELECT 1 FROM kv_store k WHERE k.kscope = 'wa_pay_nudge' AND k.kkey = CAST(b.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci)
                  ORDER BY b.id ASC LIMIT " . max(1, $limit)
            );
        } catch (Throwable $e) {
            Logger::warning('pay nudge failed: ' . $e->getMessage(), [], 'whatsapp');
            return $out;
        }
        require_once INCLUDE_PATH . '/waagentroute.php';
        foreach ($rows as $b) {
            try {
                $claimed = Database::run(
                    "INSERT IGNORE INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_pay_nudge', :k, :v, 'waai1')",
                    ['k' => (string) (int) $b['id'], 'v' => (string) time()]
                );
            } catch (Throwable $e) {
                $claimed = 0;
            }
            if ($claimed < 1) {
                continue;
            }
            $intl = WaAgentRoute::customerIntl($b);
            if ($intl === '' || !self::windowOpen($intl)) {
                $out['skipped']++;
                continue;
            }
            $ok = self::send($intl, self::text($b), (int) $b['id']);
            $ok ? $out['sent']++ : $out['skipped']++;
        }
        return $out;
    }

    /** @param array<string,mixed> $b */
    public static function text(array $b): string
    {
        $pnr  = strtoupper((string) $b['pnr']);
        $till = date('H:i', (int) strtotime((string) $b['expires_at']));
        $amt  = (float) ($b['total_amount'] ?? 0);
        $cur  = strtoupper((string) ($b['currency'] ?? 'INR')) === 'NPR' ? 'NPR ' : '₹';
        $link = appUrl('pay.php') . '?pnr=' . rawurlencode($pnr);
        return "⏳ टिकट " . $pnr . " — तपाईंको सिट " . $till . " सम्म राखिएको छ।\n"
            . ($amt > 0 ? "रकम: " . $cur . number_format($amt, 0) . "\n" : '')
            . "भुक्तानी गर्न: " . $link . "\n"
            . "तिरिसक्नुभयो भने screenshot वा UTR यहीँ पठाउनुहोस्। · Seat held till " . $till . ", pay here: " . $link;
    }

    private static function windowOpen(string $intl): bool
    {
        if (self::$windowOpen !== null) {
            return (bool) (self::$windowOpen)($intl);
        }
        return WaAgentRoute::windowOpen($intl);
    }

    private static function send(string $intl, string $text, int $bookingId): bool
    {
        if (self::$send !== null) {
            return (bool) (self::$send)($intl, $text, $bookingId);
        }
        $r = WaAgentRoute::send($intl, $text, null, null, 'pay_nudge', $bookingId);
        return !empty($r['success']);
    }
}
