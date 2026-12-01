<?php
/**
 * includes/agentleads.php — फर्कने यात्रु · return-trip leads for one agent (wc1 AE4, 2 Dec 2026).
 *
 * Most passengers are workers going between Gujarat and Nepal: a one-way trip
 * is usually followed by a trip back. This lists the agent's OWN customers who
 * travelled one way N..M days ago and have not booked again since, with a call
 * button, a WhatsApp click-to-chat (the agent presses send; no API, no template
 * cost) and "🔁 फेरि काट्नुहोस्", which opens SmartBook prefilled through the
 * ?cphone=&cname= door admin/smartbook.php already has (it never books by itself).
 *
 * PRIVACY: strictly bookings.sold_by_admin_id = the agent (the rule of
 * admin/agent-passengers.php). The "booked again?" check looks at every
 * booking with that phone but only answers yes / no - it never shows who sold it.
 * READ-ONLY. Switches: agent_leads_on (default 0), agent_leads_days ("7-120").
 */
declare(strict_types=1);

final class AgentLeads
{
    public static function enabled(): bool
    {
        return Settings::getBool('agent_leads_on', false);
    }

    /** [min, max] days since the trip, from agent_leads_days ("7-120"); bad input = 7-120. @return array{0:int,1:int} */
    public static function window(): array
    {
        $raw = trim(Settings::getString('agent_leads_days', '7-120'));
        if (preg_match('/^(\d{1,3})\s*-\s*(\d{1,3})$/', $raw, $m) !== 1) {
            return [7, 120];
        }
        $a = min(365, (int) $m[1]);
        $b = min(365, (int) $m[2]);
        if ($a > $b) {
            [$a, $b] = [$b, $a];
        }
        return [$a, max(1, $b)];
    }

    /**
     * One row per customer phone (their latest one-way trip), newest trip first.
     *
     * @return list<array{bookingId:int, pnr:string, phone:string, cc:string, idType:string, name:string, travel:string,
     *                    days:int, from:string, to:string, seats:int}>
     */
    public static function returnLeads(int $agentId, ?int $minDays = null, ?int $maxDays = null, int $limit = 200, ?string $today = null): array
    {
        if ($agentId <= 0) {
            return [];
        }
        [$dMin, $dMax] = self::window();
        $minDays = max(0, $minDays ?? $dMin);
        $maxDays = max($minDays, $maxDays ?? $dMax);
        $today   = $today ?? todayISO();
        $ccCol   = CounterDesk::hasColumn('bookings', 'contact_country_code') ? 'b.contact_country_code' : "''";
        // id_type feeds the Nepal hint in waCountry() (a Nepali citizenship card = +977).
        $idCol   = CounterDesk::hasColumn('bookings', 'id_type') ? 'b.id_type' : "''";
        try {
            $rows = Database::fetchAll(
                "SELECT b.id, b.pnr, b.contact_phone, $ccCol AS cc, $idCol AS id_type, bl.travel_date, bl.seat_count,
                        r.from_city, r.to_city,
                        (SELECT bp.full_name FROM booking_passengers bp
                          WHERE bp.booking_id = b.id AND bp.is_primary = 1 LIMIT 1) AS name
                   FROM bookings b
                   JOIN booking_legs bl ON bl.booking_id = b.id AND bl.leg_type = 'outbound'
                   JOIN schedules s ON s.id = bl.schedule_id
                   JOIN routes r ON r.id = s.route_id
                  WHERE b.sold_by_admin_id = :me
                    AND b.status IN ('confirmed','completed')
                    AND bl.travel_date BETWEEN :d1 AND :d2
                    AND b.contact_phone NOT LIKE '0000%'
                    AND NOT EXISTS (SELECT 1 FROM booking_legs rl WHERE rl.booking_id = b.id AND rl.leg_type = 'return')
                    AND NOT EXISTS (SELECT 1 FROM bookings b2 JOIN booking_legs l2 ON l2.booking_id = b2.id
                                     WHERE b2.contact_phone = b.contact_phone
                                       AND b2.status NOT IN ('cancelled','rejected','expired')
                                       AND l2.travel_date > bl.travel_date)
                  ORDER BY bl.travel_date DESC, b.id DESC
                  LIMIT 600",
                ['me' => $agentId, 'd1' => addDaysISO($today, -$maxDays), 'd2' => addDaysISO($today, -$minDays)]
            );
        } catch (Throwable $e) {
            Logger::warning('AgentLeads::returnLeads failed: ' . $e->getMessage(), [], 'agent');
            return [];
        }
        $out  = [];
        $seen = [];
        $tsToday = (int) strtotime($today . ' 12:00:00');
        foreach ($rows as $r) {
            $phone = (string) $r['contact_phone'];
            $key   = normalisePhone($phone);
            if ($key === '' || isset($seen[$key])) {
                continue;                       // one row per person: their latest trip
            }
            $seen[$key] = true;
            $out[] = [
                'bookingId' => (int) $r['id'],
                'pnr'       => (string) $r['pnr'],
                'phone'     => $phone,
                'cc'        => (string) ($r['cc'] ?? ''),
                'idType'    => (string) ($r['id_type'] ?? ''),
                'name'    => trim((string) ($r['name'] ?? '')),
                'travel'    => (string) $r['travel_date'],
                'days'      => (int) round(($tsToday - (int) strtotime((string) $r['travel_date'] . ' 12:00:00')) / 86400),
                'from'      => (string) $r['from_city'],
                'to'        => (string) $r['to_city'],
                'seats'     => max(1, (int) $r['seat_count']),
            ];
            if (count($out) >= max(1, $limit)) {
                break;
            }
        }
        return $out;
    }

    /** How many leads the home card shows. */
    public static function count(int $agentId): int
    {
        return count(self::returnLeads($agentId, null, null, 500));
    }

    /** "🔁 फेरि काट्नुहोस्" - SmartBook prefilled through its existing ?cphone=&cname= door. */
    public static function bookAgainUrl(string $phone, string $name): string
    {
        $q = ['cphone' => preg_replace('/\D/', '', $phone) ?? ''];
        if ($name !== '') {
            $q['cname'] = mb_substr($name, 0, 60);
        }
        return '/admin/smartbook.php?' . http_build_query($q);
    }

    /** The Nepali text the agent sends by hand (Devanagari first, a short English line after). */
    public static function waText(array $lead, string $agentName): string
    {
        $who = $lead['name'] !== '' ? $lead['name'] . ' जी' : 'दाजु/दिदी';
        return 'नमस्ते ' . $who . ', S Hari Global बाट।'
             . ' तपाईं ' . date('j M', (int) strtotime($lead['travel'] . ' 12:00:00')) . ' मा ' . $lead['from'] . ' → ' . $lead['to'] . ' जानुभएको थियो।'
             . ' फर्कने (' . $lead['to'] . ' → ' . $lead['from'] . ') टिकट चाहिएमा मलाई भन्नुहोस्।'
             . ($agentName !== '' ? ' — ' . $agentName : '')
             . "\nNeed a ticket back? Just reply here.";
    }

    /**
     * The dial code ('91' / '977') for the lead's number, or '' when it is not known.
     * India and Nepal share 10-digit 9x mobiles, so a bare number is placed only by
     * Notify's own hints (booking country stamp, Nepali citizenship ID, the
     * customer's account country) - never by the 91 default, which is what once
     * sent Nepali tickets to strangers in India.
     */
    public static function waCountry(array $lead): string
    {
        $d = preg_replace('/\D/', '', (string) ($lead['phone'] ?? '')) ?? '';
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            return '91';
        }
        if (strlen($d) === 13 && str_starts_with($d, '977')) {
            return '977';
        }
        if (strlen($d) !== 10) {
            return '';
        }
        require_once __DIR__ . '/notify.php';
        try {
            $hint = Notify::bookingCountryHint([
                'contact_country_code' => (string) ($lead['cc'] ?? ''),
                'id_type'              => (string) ($lead['idType'] ?? ''),
                'contact_phone'        => (string) ($lead['phone'] ?? ''),
            ]);
        } catch (Throwable $e) {
            $hint = null;
        }
        return $hint === 'NP' ? '977' : ($hint === 'IN' ? '91' : '');
    }

    /** wa.me click-to-chat with the text typed, or '' when the country (or the number) is not known. */
    public static function waLink(array $lead, string $agentName): string
    {
        $cc = self::waCountry($lead);
        if ($cc === '') {
            return '';                              // unknown country: the agent calls instead
        }
        $d = preg_replace('/\D/', '', $lead['phone']) ?? '';
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 10) {
            $d = $cc . $d;
        }
        if (strlen($d) < 11 || strlen($d) > 15) {
            return '';
        }
        return 'https://wa.me/' . $d . '?text=' . rawurlencode(self::waText($lead, $agentName));
    }
}
