<?php
/**
 * includes/ticketactions.php - every way a finished ticket leaves the desk (tkt, 22 Dec 2026).
 *
 * One list of links per confirmed booking, used by every staff "ticket ready"
 * screen: one-tap card, Sajilo, SmartBook, Booking view, Find ticket and the
 * tickets register. It only LINKS to what already exists - Ticket (PNG / PDF),
 * admin/ticket-80mm.php and TicketLink (the short, unguessable public link).
 *
 * Print / PDF / PNG links are root-relative on purpose: the desk works on the
 * staff host (.network) and the staff session - which the print audit needs -
 * lives there. Only the link that goes to the passenger is absolute (.in).
 *
 * Nothing here waits for, or sends, WhatsApp: `wa` is a wa.me link the desk taps.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class TicketActions
{
    private function __construct() {}

    /**
     * May this signed-in staff member handle this booking's ticket? The same
     * two rules as admin/ticket-80mm.php: an agent only their own sales, an
     * isolated counter only its own desk.
     */
    public static function mayHandle(array $booking): bool
    {
        if (Auth::staffActive() === null || !Auth::can('bookings.view')) {
            return false;
        }
        $scope = Auth::bookingScopeAdminId();
        if ($scope !== null && (int) ($booking['sold_by_admin_id'] ?? 0) !== $scope) {
            return false;
        }
        $desk = Auth::deskScopeCode();
        return $desk === null || ($booking['counter_code'] ?? null) === null || (string) $booking['counter_code'] === $desk;
    }

    /**
     * The links of one CONFIRMED booking, or null (no ticket yet / cancelled).
     *
     * @param array<string,mixed> $booking a bookings row (id, pnr, status, total_amount ...)
     * @return array<string,string>|null
     */
    public static function links(array $booking): ?array
    {
        $pnr = (string) ($booking['pnr'] ?? '');
        if ($pnr === '' || (string) ($booking['status'] ?? '') !== 'confirmed') {
            return null;
        }
        $png   = self::local(Ticket::imageUrl($pnr));
        $pdf   = self::local(Ticket::downloadUrl($pnr));
        $share = self::shareUrl($booking);
        $text  = self::shareText($booking, $share);
        $to    = '';
        try {
            $to = Notify::whatsappNumberFor($booking);
        } catch (Throwable) {
            $to = '';   // no usable number: wa.me opens its contact picker
        }

        return [
            'pnr'   => $pnr,
            'view'  => $png . '&view=1',
            'print' => $pdf . '&print=1',
            'p80'   => '/admin/ticket-80mm.php?pnr=' . rawurlencode($pnr),
            'pdf'   => $pdf,
            'png'   => $png,
            'share' => $share,
            'text'  => $text,
            'wa'    => 'https://wa.me/' . $to . '?text=' . rawurlencode($text),
            'find'  => '/admin/ticket-find.php?pnr=' . rawurlencode($pnr),
        ];
    }

    /** The link the passenger gets: the short code, else the keyed picture. */
    public static function shareUrl(array $booking): string
    {
        require_once INCLUDE_PATH . '/ticketlink.php';
        $short = TicketLink::forBooking((int) ($booking['id'] ?? 0));
        return $short !== '' ? $short : Ticket::imageUrl((string) $booking['pnr']) . '&view=1';
    }

    /** Short text + link. No name, phone or ID: it may be forwarded. */
    public static function shareText(array $booking, string $url): string
    {
        return '🚌 ' . Settings::getString('company_name', APP_NAME) . "\n"
            . 'टिकट पक्का भयो ✅ Ticket confirmed' . "\n"
            . 'PNR: ' . (string) $booking['pnr'] . "\n"
            . $url;
    }

    /** The button row (assets/css/ticket-acts.css + assets/js/45-ticket-acts.js, both in the admin shell). */
    public static function bar(array $booking, bool $big = false): string
    {
        $l = self::links($booking);
        if ($l === null) {
            return '';
        }
        $e = static fn(string $v): string => Security::e($v);
        $a = static fn(string $cls, string $href, string $label, string $extra = ''): string
            => '<a class="tka' . $cls . '" href="' . $e($href) . '" ' . $extra . '>' . $label . '</a>';
        $new = 'target="_blank" rel="noopener"';

        return '<div class="tka-row' . ($big ? ' tka-row--big' : '') . '" role="group" aria-label="Ticket ' . $e($l['pnr']) . '">'
            . $a(' tka--main', $l['print'], '🖨️ प्रिन्ट · Print A4', $new)
            . $a('', $l['p80'], '🧾 80 mm', $new)
            . $a('', $l['pdf'], '📄 PDF', 'download')
            . $a('', $l['png'], '🖼️ PNG', 'download="SHG-Ticket-' . $e($l['pnr']) . '.png"')
            . '<button type="button" class="tka" data-tka="share" data-url="' . $e($l['share']) . '" data-text="' . $e($l['text']) . '">📤 सेयर · Share</button>'
            . $a(' tka--wa', $l['wa'], '💬 WhatsApp', $new)
            . '<button type="button" class="tka" data-tka="copy" data-url="' . $e($l['share']) . '">🔗 लिङ्क कपी · Copy link</button>'
            . $a('', $l['view'], '👁 हेर्नुहोस् · View', $new)
            . '</div>';
    }

    /**
     * One audit row per print (who / what / when / IP / device - Logger::audit),
     * with the running copy number. A browser's PDF viewer may ask for the same
     * file twice, so the same print by the same person within 20 s is one row.
     *
     * @param string $kind a4 | 80mm | pdf | duplicate | png-duplicate
     */
    public static function auditPrint(string $pnr, string $kind): void
    {
        $me = (int) (Auth::staffActive()['id'] ?? 0);
        if ($me <= 0 || $pnr === '') {
            return;
        }
        try {
            $detail = 'Ticket ' . $kind;
            if (Database::exists(
                "SELECT 1 FROM audit_logs WHERE action = 'ticket.print' AND entity_id = :p AND actor_id = :a
                    AND detail LIKE :d AND created_at > NOW() - INTERVAL 20 SECOND",
                ['p' => $pnr, 'a' => $me, 'd' => $detail . ' %']
            )) {
                return;
            }
            $n = (int) Database::scalar(
                "SELECT COUNT(*) FROM audit_logs WHERE action = 'ticket.print' AND entity_id = :p", ['p' => $pnr], 0
            );
            Logger::audit('ticket.print', 'booking', $pnr, ['copies' => $n], ['copies' => $n + 1, 'kind' => $kind], $detail);
        } catch (Throwable $e) {
            Logger::warning('ticket print audit failed: ' . $e->getMessage(), ['pnr' => $pnr]);   // the paper still comes out
        }
    }

    /** Absolute app URL -> root-relative, so it stays on the host the desk is using. */
    private static function local(string $url): string
    {
        $base = rtrim(APP_URL, '/');
        return $base !== '' && str_starts_with($url, $base . '/') ? substr($url, strlen($base)) : $url;
    }
}
