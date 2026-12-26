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
     * two rules as the ticket register: an agent only their own sales, an
     * isolated counter only its own desk (CounterDesk::bookingVisible).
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
        return CounterDesk::bookingVisible((int) ($booking['id'] ?? 0));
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
        $trip  = self::trip($booking);
        $text  = self::shareText($booking, $share, $trip);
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
            // tix1: a passenger without WhatsApp - the seller's own phone sends it ('' = no usable number)
            'sms'   => $to !== '' ? self::smsHref($to, self::smsText($booking, $share, $trip)) : '',
            'tel'   => $to !== '' ? 'tel:+' . $to : '',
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

    /**
     * tix1 (24 Dec 2026): what the passenger must know to catch the bus, read once for the share text, the SMS and
     * ticket/view.php. The pickup clock is the passenger's own (Boarding::pickupTs), not the route's departure.
     *
     * @return array{date:string,time:string,shortDate:string,hm:string,stop:string,drop:string,lat:?float,lng:?float,seats:string,due:float,off:bool,back:string}
     */
    public static function trip(array $booking): array
    {
        $out = ['date' => '', 'time' => '', 'shortDate' => '', 'hm' => '', 'stop' => '', 'drop' => '', 'lat' => null, 'lng' => null,
                'seats' => '', 'due' => 0.0, 'off' => false, 'back' => ''];
        try {
            $bid  = (int) ($booking['id'] ?? 0);
            $legs = Database::fetchAll(
                'SELECT l.id, l.travel_date, l.boarding_stop, l.drop_stop, l.boarding_time, s.id AS sid, s.slot, s.status AS trip_status,
                        r.id AS rid, COALESCE(s.dep_time_override, r.dep_time) AS dep, r.dep_time AS route_dep
                   FROM booking_legs l JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
                  WHERE l.booking_id = :b ORDER BY l.id', ['b' => $bid]);
            $words = static fn(string $s): string => trim((string) preg_replace(['/\s*\[[^\]]*\]\s*$/u', '/\s*@\s*\d{1,2}:\d{2}\s*$/u'], '', trim($s)));
            foreach ($legs as $i => $l) {
                $ts = Boarding::pickupTs((string) $l['travel_date'], (string) $l['boarding_stop'], $l['boarding_time'] !== null ? (string) $l['boarding_time'] : null,
                    (string) $l['dep'], (string) $l['route_dep'], (int) ($l['slot'] ?? 1), (int) $l['rid']);
                if ($ts <= 0) { continue; }
                if ($i > 0) {
                    $out['back'] = formatDate((string) $l['travel_date'], 'D, j M Y');
                    continue;
                }
                $hm    = date('H:i', $ts);
                $zoned = class_exists('Ticket') ? Ticket::zonedTime($hm, Ticket::companyOf($booking)) : '';
                // a pickup after midnight is the next calendar day - the date said here is the day to be at the stop
                $out = ['date' => formatDate(date('Y-m-d', $ts), 'D, j M Y'), 'time' => $zoned !== '' ? $zoned : $hm,
                        'shortDate' => date('d M', $ts), 'hm' => $hm,
                        'stop' => $words((string) $l['boarding_stop']), 'drop' => $words((string) $l['drop_stop']),
                        'off' => (string) $l['trip_status'] === 'cancelled'] + $out;
                if (preg_match('/\[\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\]\s*$/', (string) $l['boarding_stop'], $m) === 1
                    && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180 && ((float) $m[1] !== 0.0 || (float) $m[2] !== 0.0)) {
                    $out['lat'] = (float) $m[1];
                    $out['lng'] = (float) $m[2];
                }
                $mode  = (string) (($booking['booking_mode'] ?? '') ?: 'sharing');
                $coach = Seats::coachForSchedule((int) $l['sid']);
                $out['seats'] = implode(', ', array_map(static fn(array $s): string => Seats::displayLabel((string) $s['seat_no'], $coach, $mode),
                    Database::fetchAll('SELECT seat_no FROM booking_seats WHERE booking_id = :b AND leg_id = :l AND released_at IS NULL ORDER BY seat_no',
                        ['b' => $bid, 'l' => (int) $l['id']])));
            }
            require_once INCLUDE_PATH . '/advancepay.php';
            $out['due'] = max(0.0, round((float) ($booking['total_amount'] ?? 0) - AdvancePay::verified($bid), 2));
        } catch (Throwable $e) {
            Logger::warning('ticket trip facts: ' . $e->getMessage(), ['pnr' => (string) ($booking['pnr'] ?? '')]);   // the link alone still goes
        }
        return $out;
    }

    /**
     * Short text + link. No name, phone or ID: it may be forwarded.
     * $head = the first line under the company name (a changed ticket says so).
     */
    public static function shareText(array $booking, string $url, ?array $trip = null, string $head = ''): string
    {
        $t = $trip ?? self::trip($booking);
        return implode("\n", array_filter([
            '🚌 ' . Settings::getString('company_name', APP_NAME),
            $head !== '' ? $head : 'टिकट पक्का भयो ✅ Ticket confirmed',
            'PNR: ' . (string) $booking['pnr'],
            $t['date'] !== '' ? '📅 ' . $t['date'] . ($t['time'] !== '' ? ' · ' . $t['time'] : '') : '',
            $t['stop'] !== '' ? '📍 चढ्ने: ' . $t['stop'] : '',
            $t['drop'] !== '' ? '🏁 झर्ने: ' . $t['drop'] : '',
            $t['seats'] !== '' ? '💺 सिट: ' . $t['seats'] : '',
            $t['back'] !== '' ? '↩️ फर्किने: ' . $t['back'] : '',
            $t['due'] > 0 ? '💵 तिर्न बाँकी: ' . Ticket::moneyParts($booking, (float) $t['due'])['main'] : '',
            $url,
        ], 'strlen'));
    }

    /** One plain-English SMS (Devanagari would make it three). */
    private static function smsText(array $booking, string $url, array $t, string $head = 'Bus ticket'): string
    {
        $ascii = static fn(string $s): string => trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\x20-\x7E]/u', ' ', $s)));
        $stop  = $ascii(Boarding::stopDisplay($t['stop'])['name']);
        return implode(' ', array_filter([
            'S Hari Global: ' . $head . ' ' . (string) $booking['pnr'] . '.',
            $t['shortDate'] !== '' ? $t['shortDate'] . ' ' . $t['hm'] . ($stop !== '' ? ' ' . $stop : '') . '.' : '',
            $t['seats'] !== '' ? 'Seat ' . $ascii($t['seats']) . '.' : '',
            $t['due'] > 0 ? 'To pay ' . Ticket::moneyParts($booking, (float) $t['due'])['main'] . '.' : '',
            $url,
        ], 'strlen'));
    }

    /** "?&body=" is the form both Android and iPhone read. */
    private static function smsHref(string $intl, string $text): string
    {
        return 'sms:+' . $intl . '?&body=' . rawurlencode($text);
    }

    /**
     * tix1: after a date / seat change or a cancel - did the passenger hear of it? If the automatic WhatsApp did not
     * go out (or the ticket is cancelled) the desk gets one strip: WhatsApp / SMS / call, the words already written.
     * '' when they were told, when nothing changed in this request, or when this login may not handle the ticket.
     * No refund words on purpose: the office settles money by hand.
     */
    public static function tellLast(): string
    {
        $r = class_exists('TicketSync') ? TicketSync::last() : null;
        if ($r === null || !empty($r['deferred'])) {
            return '';
        }
        try {
            foreach (['Qr' => 'qr', 'Pdf' => 'pdf', 'Ticket' => 'ticket', 'Notify' => 'notify'] as $cls => $file) {
                if (!class_exists($cls)) { require_once INCLUDE_PATH . '/' . $file . '.php'; }
            }
            $b = Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) ($r['bookingId'] ?? 0)]);
            if ($b === null || !self::mayHandle($b) || Notify::usablePhone((string) ($b['contact_phone'] ?? '')) === '') {
                return '';
            }
            $off = (string) $b['status'] === 'cancelled';
            if (!$off && ((string) $b['status'] !== 'confirmed' || empty($r['hadTicket']))) {
                return '';
            }
            /* money taken, another agent credited, a payment row corrected: the ticket the passenger holds is still right */
            if (!$off && in_array((string) ($r['kind'] ?? ''), ['paid', 'agent', 'payment', 'reconfirm'], true)) {
                return '';
            }
            $to = Notify::whatsappNumberFor($b);
            if ($to === '') {
                return '';
            }
            $l = null;
            if ($off) {
                $office = Settings::officePhone();
                $day    = (string) Database::scalar('SELECT MIN(travel_date) FROM booking_legs WHERE booking_id = :b', ['b' => (int) $b['id']], '');
                $sent   = (string) Database::scalar("SELECT status FROM message_logs WHERE booking_id = :b AND purpose = 'booking_cancelled' ORDER BY id DESC LIMIT 1", ['b' => (int) $b['id']], '') === 'sent';
                $text = '🚌 ' . Settings::getString('company_name', APP_NAME) . "\n" . 'टिकट रद्द भयो · Ticket cancelled' . "\n"
                    . 'PNR: ' . (string) $b['pnr'] . ($day !== '' ? "\n" . '📅 ' . formatDate($day) : '') . "\n" . 'पुरानो टिकट नचलाउनुहोस् · Do not travel on the old ticket' . ($office !== '' ? "\n" . 'अफिस · Office: ' . $office : '');
                $sms  = 'S Hari Global: Ticket ' . (string) $b['pnr'] . ($day !== '' ? ' of ' . date('j M', (int) strtotime($day)) : '') . ' is cancelled. Do not travel on it.' . ($office !== '' ? ' Office ' . $office : '');
            } else {
                $sent = !empty($r['notified']);   // tix1: only "the provider took it" - Meta's billing refusal comes later
                $l    = self::changed($b);
                if ($l === null) {
                    return '';
                }
            }
            $l ??= self::tell($to, $text, $sms);
        } catch (Throwable $e) {
            Logger::warning('ticket tell strip: ' . $e->getMessage());
            return '';
        }
        $e = static fn(string $v): string => Security::e($v);
        return '<div class="tka-tell"><b>📣 ' . ($sent ? 'WhatsApp पठाइयो। पुगेन भने यहाँबाट पठाउनुहोस् · Sent; if it did not arrive, send from here' : ($off ? 'यात्रुलाई रद्द भएको खबर गर्नुहोस् · Tell the passenger' : 'यात्रुलाई नयाँ टिकट पुगेको छैन — आफैँ पठाउनुहोस् · Send the changed ticket'))
            . '</b><div class="tka-row">'
            . '<a class="tka tka--wa" href="' . $e($l['wa']) . '" target="_blank" rel="noopener">💬 WhatsApp</a>'
            . '<a class="tka tka--sms" href="' . $e($l['sms']) . '">✉️ SMS</a>'
            . '<a class="tka" href="' . $e($l['tel']) . '">📞 फोन · Call</a></div></div>';
    }

    /**
     * tix2 (25 Dec 2026): the ways to tell a passenger their ticket CHANGED, words already written (tellLast, BusMove).
     * $legNote = one extra line for a moved return leg: the text itself leads with the first leg. null = not a
     * confirmed ticket, no usable number, or not this login's booking.
     *
     * @return array{wa:string,sms:string,tel:string}|null
     */
    public static function changed(array $booking, string $head = '', string $legNote = ''): ?array
    {
        if ((string) ($booking['status'] ?? '') !== 'confirmed' || !self::mayHandle($booking)
            || Notify::usablePhone((string) ($booking['contact_phone'] ?? '')) === '') {
            return null;
        }
        $to = Notify::whatsappNumberFor($booking);
        if ($to === '') {
            return null;
        }
        $url   = self::shareUrl($booking);
        $trip  = self::trip($booking);
        $head  = ($head !== '' ? $head : 'तपाईंको टिकट बदलियो 🔁 Ticket changed — पुरानो नचलाउनुहोस्') . ($legNote !== '' ? "\n" . $legNote : '');
        $ascii = $legNote !== '' ? trim((string) preg_replace(['/[^\x20-\x7E]+/u', '/\s+/'], ' ', $legNote), ' :') : '';
        return self::tell($to, self::shareText($booking, $url, $trip, $head),
            self::smsText($booking, $url, $trip, 'Ticket CHANGED' . ($ascii !== '' ? ' (return bus ' . $ascii . ')' : '')));
    }

    /** @return array{wa:string,sms:string,tel:string} */
    private static function tell(string $to, string $text, string $sms): array
    {
        return ['wa' => 'https://wa.me/' . $to . '?text=' . rawurlencode($text), 'sms' => self::smsHref($to, $sms), 'tel' => 'tel:+' . $to];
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
            . ($l['sms'] !== '' ? $a(' tka--sms', $l['sms'], '✉️ SMS') : '')
            . ($l['tel'] !== '' ? $a('', $l['tel'], '📞 फोन · Call') : '')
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
