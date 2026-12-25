<?php
/**
 * =====================================================================
 *  CutPlace - WHERE a ticket was cut and by whom (25 Dec 2026).
 *
 *  Owner: "ticket ko QR ma ni tei thau aaos, scanner le jun bata kateko dekhaos - trace garna
 *  sajilo". One answer for the printed QR, the gate scanner, the staff API, the driver's scan
 *  and the verify page, so none of them can disagree.
 *
 *  Only facts frozen on the sale are used: bookings.counter_code (the counter of the person who
 *  pressed the button, stamped by BookingService::deskStamp) and the two admin ids. A sale with
 *  no counter on it is never given one afterwards - a wrong town is worse than none - it says the
 *  agent's own code instead, else OFFICE / COUNTER / ONLINE.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CutPlace
{
    /** Does the printed QR carry the place? (settings ticket_qr_counter_on, default ON) */
    public static function qrOn(): bool
    {
        return Settings::getBool('ticket_qr_counter_on', true);
    }

    /**
     * @param array<string, mixed> $b a bookings row (id at least)
     * @return array{kind: string, code: string, town: string, label: string, flag: string,
     *               by: string, seller: string, sellerCode: string, at: string, qr: string}
     *         kind = desk | agent | office | online; code = NPJ / SHG-0029 / COUNTER / OFFICE / ONLINE;
     *         by = who pressed the button; seller = the agent credited, when it is somebody else;
     *         qr = the words for the QR ("NPJ Nepalgunj"), ASCII, no pipe
     */
    public static function of(array $b): array
    {
        static $memo = [];
        $id = (int) ($b['id'] ?? 0);
        if ($id > 0 && isset($memo[$id])) {
            return $memo[$id];
        }
        $row = [];
        try {
            $by  = CounterDesk::hasColumn('bookings', 'booked_by_admin_id') ? 'b.booked_by_admin_id' : 'NULL';
            $cc  = CounterDesk::stampColumn() ? 'b.counter_code' : 'NULL';
            $row = $id > 0 ? (Database::fetch(
                "SELECT b.source, b.created_at, b.sold_by_admin_id AS sold, $by AS cut, $cc AS desk,
                        s.full_name AS sold_name, s.role AS sold_role, c.full_name AS cut_name
                   FROM bookings b
                   LEFT JOIN admins s ON s.id = b.sold_by_admin_id
                   LEFT JOIN admins c ON c.id = $by
                  WHERE b.id = :i LIMIT 1", ['i' => $id]) ?? []) : [];
        } catch (Throwable $e) {
            $row = [];
        }
        $desk = strtoupper(trim((string) ($row['desk'] ?? ($b['counter_code'] ?? ''))));
        $sold = (int) ($row['sold'] ?? ($b['sold_by_admin_id'] ?? 0));
        $cut  = (int) ($row['cut'] ?? 0);
        $src  = strtolower(trim((string) ($row['source'] ?? ($b['source'] ?? ''))));
        $sellerCode = '';
        if ($sold > 0) {
            if (!class_exists('AgentWallet')) {
                require_once __DIR__ . '/agentwallet.php';
            }
            $sellerCode = AgentWallet::agentCodeLabel($sold);
        }

        $flag = '';
        $town = '';
        if ($desk !== '') {
            $name  = (string) (CounterDesk::get($desk)['name'] ?? '');
            $kind  = 'desk';
            $code  = $desk;
            $town  = $name !== '' ? CounterDesk::townOf($name) : '';
            $label = CounterDesk::label($desk, $name);
            $flag  = $name !== '' ? CounterDesk::flag($desk) : '';
        } elseif ($sellerCode !== '' || (string) ($row['sold_role'] ?? '') === 'agent') {
            $kind  = 'agent';
            $code  = $sellerCode !== '' ? $sellerCode : 'AGENT';
            $label = 'एजेन्ट · Agent' . ($sellerCode !== '' ? ' ' . $sellerCode : '');
        } elseif ($sold > 0 || $cut > 0 || $src === 'counter' || $src === 'admin') {
            $kind  = 'office';
            $code  = $src === 'counter' ? 'COUNTER' : 'OFFICE';
            $label = $src === 'counter' ? 'काउन्टर · Counter' : 'कार्यालय · Office';
        } else {
            $kind  = 'online';
            $code  = 'ONLINE';
            $label = 'अनलाइन · Online';
        }
        $soldName = trim((string) ($row['sold_name'] ?? ''));
        $by       = trim((string) ($row['cut_name'] ?? ''));
        if ($by === '') {
            $by = $soldName;
        }
        $qr  = trim((string) preg_replace('/[^A-Za-z0-9 \-]+/', ' ', $code . ' ' . (string) preg_replace('/[^\x20-\x7E]/', '', $town)));
        $out = ['kind' => $kind, 'code' => $code, 'town' => $town, 'label' => $label, 'flag' => $flag, 'by' => $by,
                'seller' => $soldName !== '' && $soldName !== $by ? $soldName : '', 'sellerCode' => $sellerCode,
                'at' => (string) ($row['created_at'] ?? ($b['created_at'] ?? '')), 'qr' => mb_substr((string) preg_replace('/ {2,}/', ' ', $qr), 0, 28)];
        if ($id > 0 && $row !== [] && PHP_SAPI !== 'cli') {
            $memo[$id] = $out;
        }
        return $out;
    }

    /** "&c=NPJ" for the ticket's verify link in a QR: readable by any phone camera; the page and the gate use the database, never this. */
    public static function urlTag(array $b): string
    {
        if (!self::qrOn()) {
            return '';
        }
        try {
            $c = (string) preg_replace('/[^A-Za-z0-9\-]/', '', self::of($b)['code']);
            return $c === '' ? '' : '&c=' . $c;
        } catch (Throwable $e) {
            return '';
        }
    }

    /** The QR's own field ('' = switched off or unknown). */
    public static function qrField(array $b): string
    {
        try {
            return self::qrOn() ? self::of($b)['qr'] : '';
        } catch (Throwable $e) {
            return '';
        }
    }
}
