<?php
/**
 * =====================================================================
 *  ScanGate — the boarding gate's rules in one place (3 Dec 2026, ag1).
 *
 *  Moved word for word out of admin/scan.php (scan_check, scan_alert,
 *  SCAN_WORDS, SCAN_BAD), which now calls these, so the conductor's page
 *  and the staff app's POST /api/v2/agent/scan give the SAME verdict:
 *
 *    check()    one booking -> outcome / tone / canBoard / needNote /
 *               needId / cash / flags (priority order, unchanged)
 *    alert()    the panel bell (+ office WhatsApp only while
 *               fraud_scan_whatsapp is on) for a bad outcome; never throws
 *    classify() a scanned code -> [pnr, signed|forged|unsigned|foreign],
 *               the same reading admin/scan.php does on a camera scan
 *
 *  Nothing here boards, cancels, voids or refunds a ticket:
 *  BookingService::markBoarded() stays the one write path for boarding.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class ScanGate
{
    /** Outcome words for the bell, the audit and the big screen. */
    public const WORDS = [
        'valid'          => ['VALID · मान्य · वैध', 'Ready to board · चढ्न दिनुहोस्'],
        'not_found'      => ['NOT FOUND · भेटिएन', 'No booking with this reference — treat the ticket as fake and check ID.'],
        'forged'         => ['FORGED QR · नक्कली QR', 'This QR claims to be ours but its signature does not match. Do not board.'],
        'foreign'        => ['NOT OUR TICKET · हाम्रो होइन', 'That code is not a S Hari Global ticket.'],
        'not_confirmed'  => ['NOT CONFIRMED · पक्का भएको छैन', 'Payment not verified — do not board. Ask the office.'],
        'cancelled'      => ['CANCELLED · रद्द', 'This ticket was cancelled. Do not board.'],
        'voided'         => ['VOIDED · अमान्य', 'This ticket was voided (replaced or corrected). Ask for the new ticket.'],
        'already'        => ['ALREADY BOARDED · पहिल्यै चढिसक्यो', 'This ticket has been used. Do NOT board again.'],
        'trip_cancelled' => ['TRIP CANCELLED · यात्रा रद्द', 'The office cancelled this departure.'],
        'wrong_bus'      => ['WRONG BUS · अर्को बस', 'This ticket is for a different bus / departure.'],
        'wrong_date'     => ['WRONG DATE · अर्को दिन', 'This ticket is for another travel date.'],
        'unsigned'       => ['CHECK PHOTO ID · परिचयपत्र हेर्नुहोस्', 'Unsigned on-screen QR — the booking is real; match the name with a photo ID.'],
        'cod'            => ['COLLECT CASH · नगद लिनुहोस्', 'Cash on boarding — collect it before the passenger boards.'],
    ];

    public const BAD = ['not_found', 'forged', 'foreign', 'not_confirmed', 'cancelled', 'voided', 'already', 'trip_cancelled', 'wrong_bus', 'wrong_date'];

    /**
     * Everything the gate must know about one booking, in priority order.
     *
     * @param array<string,mixed> $b BookingService::detail()
     * @return array{outcome:string, tone:string, canBoard:bool, needNote:bool, needId:bool, cash:float,
     *               leg:array<string,mixed>, flags:list<string>}
     */
    public static function check(array $b, int $tripId, ?string $qrState): array
    {
        $legs = (array) ($b['legs'] ?? []);
        $rel  = $legs;
        if ($tripId > 0) {
            $rel = array_values(array_filter($legs, static fn(array $l): bool => (int) ($l['schedule_id'] ?? 0) === $tripId));
        }
        $today = date('Y-m-d');
        $yday  = date('Y-m-d', strtotime('-1 day'));
        $leg = null;
        foreach ($rel as $l) {
            if (in_array((string) ($l['travel_date'] ?? ''), [$today, $yday], true)) {
                $leg = $l;
                break;
            }
        }
        $dateOk = $leg !== null;
        $leg = $leg ?? ($rel[0] ?? ($legs[0] ?? []));

        $tk      = $b['ticket'] ?? null;
        $status  = (string) ($b['status'] ?? '');
        $pay     = $b['payment'] ?? null;
        $cash    = ($pay !== null && (string) ($pay['status'] ?? '') === 'cod_pending')
            ? (float) ($pay['amount'] ?? ($b['total_amount'] ?? 0)) : 0.0;   // tix1: 0 left to pay is 0, not the whole fare

        $r = ['outcome' => 'valid', 'tone' => 'green', 'canBoard' => true, 'needNote' => false, 'needId' => false,
              'cash' => $cash, 'leg' => $leg, 'flags' => []];
        $hard = static function (string $o) use (&$r): array {
            $r['outcome'] = $o;
            $r['tone'] = 'red';
            $r['canBoard'] = false;
            $r['cash'] = 0.0;
            return $r;
        };

        if ($status === 'cancelled') {
            return $hard('cancelled');
        }
        if ($status !== 'confirmed') {
            return $hard('not_confirmed');
        }
        if ($tk === null || (int) ($tk['is_void'] ?? 0) === 1) {
            return $hard('voided');
        }
        if (!empty($tk['scanned_at']) || (int) ($tk['scan_count'] ?? 0) > 0) {
            return $hard('already');
        }

        // soft checks: the crew may override with a written reason
        if ((string) ($leg['schedule_status'] ?? '') === 'cancelled') {
            $r['flags'][] = 'trip_cancelled';
        }
        if ($tripId > 0 && $rel === []) {
            $r['flags'][] = 'wrong_bus';
        }
        if (!$dateOk && !in_array('wrong_bus', $r['flags'], true)) {
            $r['flags'][] = 'wrong_date';
        }
        if ($qrState === 'unsigned') {
            $r['flags'][] = 'unsigned';
            $r['needId'] = true;
        }
        if ($cash > 0) {
            $r['flags'][] = 'cod';
        }
        $r['needNote'] = array_intersect($r['flags'], ['trip_cancelled', 'wrong_bus', 'wrong_date']) !== [];

        if ($r['flags'] !== []) {
            $r['outcome'] = $r['flags'][0];
            $r['tone'] = array_intersect($r['flags'], ['trip_cancelled', 'wrong_bus']) !== [] ? 'red' : 'amber';
        }
        return $r;
    }

    /** Ring the bell (and optionally the office WhatsApp) for a bad scan. Never throws. */
    public static function alert(string $outcome, string $pnr, string $who, int $tripId): void
    {
        if (!in_array($outcome, self::BAD, true)) {
            return;
        }
        try {
            if (!class_exists('AdminAlerts')) {
                require_once __DIR__ . '/adminalerts.php';
            }
            $title = '⛔ ' . (self::WORDS[$outcome][0] ?? strtoupper($outcome)) . ($pnr !== '' ? ' · ' . $pnr : '');
            $link  = $pnr !== '' && Security::isValidPnr($pnr) && !in_array($outcome, ['not_found', 'foreign'], true)
                ? '/admin/booking-view.php?pnr=' . rawurlencode($pnr) : '/admin/scan.php';
            AdminAlerts::push('fake_scan', mb_substr($title, 0, 120), 'Scanned at the gate by ' . $who . ($tripId > 0 ? ' · trip #' . $tripId : '') . ' — ' . (self::WORDS[$outcome][1] ?? ''),
                $link, '⛔', 'fakescan:' . ($pnr !== '' ? $pnr : 'x') . ':' . $outcome . ':' . date('YmdH'));
            if (Settings::getBool('fraud_scan_whatsapp', false)) {
                if (!class_exists('Notify')) {
                    require_once INCLUDE_PATH . '/notify.php';
                }
                if (class_exists('EventBus') && !EventBus::claim('fakescanwa:' . $pnr . ':' . $outcome . ':' . date('YmdH'), 'ticket.scan')) {
                    return;
                }
                Notify::adminNote('⛔ Gate scan: ' . (self::WORDS[$outcome][0] ?? $outcome), [
                    'PNR' => $pnr !== '' ? $pnr : '—', 'By' => $who, 'Time' => date('j M, g:i A'),
                ]);
            }
        } catch (Throwable $e) {
            Logger::warning('scan alert failed', ['e' => $e->getMessage()]);
        }
    }

    /**
     * A scanned code (camera QR, Code 128 barcode or its typed text) as
     * admin/scan.php reads it: [pnr, state]. state = signed (the server's
     * key matches), forged (our shape, wrong signature), unsigned (the app's
     * on-screen QR: real booking, photo ID needed) or foreign (not ours).
     *
     * @return array{0:string, 1:string}
     */
    public static function classify(string $raw): array
    {
        $raw = trim($raw);
        if (Ticket::looksLikeScanCode($raw)) {
            $v = Ticket::verifyScanCode($raw);
            return $v !== null ? [$v, 'signed'] : ['', 'forged'];
        }
        $v = Ticket::verifyQrPayload($raw);
        if ($v !== null) {
            return [$v, 'signed'];
        }
        if (str_starts_with($raw, 'SHG-TICKET|')) {
            $pp = explode('|', $raw);
            return [(isset($pp[1]) && Security::isValidPnr((string) $pp[1])) ? strtoupper((string) $pp[1]) : '', 'forged'];
        }
        if (preg_match('/SHG-[A-Z0-9\-]{4,36}/i', $raw, $m)) {
            return [strtoupper($m[0]), 'unsigned'];
        }
        return ['', 'foreign'];
    }
}
