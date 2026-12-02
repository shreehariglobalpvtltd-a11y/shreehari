<?php
/**
 * =====================================================================
 *  ViaSocket — the app's events go to the owner's viaSocket flow (vs1, 2 Dec 2026).
 *  Owner: "viasocket api key ... sab ko lagi jodeu app ma".
 *
 *  Every EventBus::emit (new booking, ticket confirmed, payment proof, cancel, expired, boarded,
 *  bus departed / at the border / arrived / delayed / cancelled, few seats left, new agent) is
 *  written to hook_outbox as one small JSON event; cron/viasocket.php POSTs it to the owner's
 *  viaSocket webhook URL (a flow whose trigger is "Webhook"), so viaSocket can carry it on to
 *  Google Sheets, Gmail, Slack, a CRM ... without any code here.
 *
 *  Rules:
 *   - OFF until the owner switches it on AND saves a webhook URL (viasocket_on + viasocket_hook_secret).
 *   - The URL must be https on viasocket.com / sokt.io (nothing else: no other host gets our data,
 *     no redirect is followed).
 *   - The saved viaSocket API key is sealed (SecretBox 'viasocket'), never shown again, and sent only
 *     to that URL as the "authkey" header (viaSocket's own header) - flows that check it can.
 *   - Names / phones only while viasocket_pii_on (default on - it is the owner's own account).
 *   - queue() never throws and never slows a booking: one INSERT; the POST happens in the cron.
 *   - Retries: 1, 5, 15, 60, 240 min, then 'failed' (kept 30 days, "Retry" on the page).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class ViaSocket
{
    public const TARGET    = 'viasocket';
    public const KEY_BOX   = 'viasocket_api_key_box';
    public const URL_KEY   = 'viasocket_hook_secret';      // the webhook URL (a secret: anyone holding it can post into the flow)
    public const HOSTS     = ['viasocket.com', 'sokt.io'];
    public const BACKOFF_M = [1, 5, 15, 60, 240];           // minutes before try 2, 3, 4, 5, 6
    public const KEEP_DAYS = 30;

    /** event => [Nepali, English] - the events the owner can tick. */
    public const EVENTS = [
        'booking.created'          => ['नयाँ बुकिङ', 'New booking'],
        'booking.approved'         => ['टिकट पक्का (पैसा पुष्टि)', 'Ticket confirmed'],
        'booking.payment_uploaded' => ['भुक्तानी प्रमाण आयो', 'Payment proof sent'],
        'booking.cod_settled'      => ['बोर्डिङमा पैसा लियो', 'Pay-at-boarding settled'],
        'booking.rejected'         => ['भुक्तानी अस्वीकार', 'Payment rejected'],
        'booking.cancelled'        => ['बुकिङ रद्द', 'Booking cancelled'],
        'booking.expired'          => ['होल्ड सकियो (नतिरेको)', 'Unpaid hold expired'],
        'booking.boarded'          => ['यात्री बस चढे', 'Passenger boarded'],
        'trip.departed'            => ['बस छुट्यो', 'Bus departed'],
        'trip.border'              => ['बस बोर्डर पुग्यो', 'Bus at the border'],
        'trip.arrived'             => ['बस पुग्यो', 'Bus arrived'],
        'trip.delayed'             => ['बस ढिलो', 'Bus delayed'],
        'trip.cancelled'           => ['ट्रिप रद्द', 'Trip cancelled'],
        'seats.low'                => ['सिट थोरै बाँकी', 'Few seats left'],
        'agent.registered'         => ['नयाँ एजेन्ट', 'New agent'],
    ];

    /** Test hook: fn(string $url, string $json, array $headers): array{0:int,1:string} (code, error). */
    public static $transport = null;

    /* ---------------- settings ---------------- */

    public static function on(): bool
    {
        return Settings::getBool('viasocket_on', false) && self::url() !== '';
    }

    /** The saved webhook URL when it is a valid viaSocket URL, else ''. */
    public static function url(): string
    {
        $u = trim(Settings::getString(self::URL_KEY, ''));
        return self::validUrl($u) ? $u : '';
    }

    /** https + a viaSocket host (exact or a sub-domain), no user:pass@, no odd port. */
    public static function validUrl(string $u): bool
    {
        if ($u === '' || strlen($u) > 500 || preg_match('/\s/', $u) === 1) {
            return false;
        }
        $p = parse_url($u);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || isset($p['user']) || isset($p['pass'])
            || (isset($p['port']) && (int) $p['port'] !== 443)) {
            return false;
        }
        $h = strtolower(rtrim((string) ($p['host'] ?? ''), '.'));
        foreach (self::HOSTS as $ok) {
            if ($h === $ok || str_ends_with($h, '.' . $ok)) {
                return true;
            }
        }
        return false;
    }

    /** The ticked events ('' in the setting = every event). @return list<string> */
    public static function events(): array
    {
        $raw = trim(Settings::getString('viasocket_events', ''));
        if ($raw === '') {
            return array_keys(self::EVENTS);
        }
        return array_values(array_intersect(array_keys(self::EVENTS), array_map('trim', explode(',', $raw))));
    }

    public static function wanted(string $event): bool
    {
        return isset(self::EVENTS[$event]) && in_array($event, self::events(), true);
    }

    public static function piiOn(): bool
    {
        return Settings::getBool('viasocket_pii_on', true);
    }

    public static function hasKey(): bool
    {
        return Settings::getString(self::KEY_BOX, '') !== '';
    }

    private static function key(): string
    {
        $box = Settings::getString(self::KEY_BOX, '');
        if ($box === '') {
            return '';
        }
        if (!class_exists('SecretBox')) {
            require_once __DIR__ . '/secretbox.php';
        }
        return SecretBox::open($box, 'viasocket');
    }

    /** Seal and save the API key ('' removes it). Throws when it cannot be sealed. */
    public static function saveKey(string $plain): void
    {
        $plain = trim($plain);
        if ($plain === '') {
            Settings::set(self::KEY_BOX, '', 'string', 'integrations', false);
            return;
        }
        if (strlen($plain) > 300 || preg_match('/[\x00-\x1F\x7F]/', $plain) === 1) {
            throw new RuntimeException('यो key मिलेन · This key does not look right.');
        }
        if (!class_exists('SecretBox')) {
            require_once __DIR__ . '/secretbox.php';
        }
        Settings::set(self::KEY_BOX, SecretBox::seal($plain, 'viasocket'), 'string', 'integrations', false);
    }

    /* ---------------- queue (called by EventBus::emit) ---------------- */

    /** One outbox row for this event when the bridge is on and the event is ticked. Never throws. */
    public static function queue(string $event, array $data): bool
    {
        try {
            if (!self::on() || !self::wanted($event)) {
                return false;
            }
            $payload = self::build($event, $data);
            Database::insert('hook_outbox', [
                'target'  => self::TARGET,
                'event'   => substr($event, 0, 50),
                'ref'     => substr((string) ($payload['booking']['pnr'] ?? ($payload['trip']['schedule_id'] ?? ($payload['agent']['admin_id'] ?? ''))), 0, 60),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
                'status'  => 'pending',
            ]);
            return true;
        } catch (Throwable $e) {
            try {
                Logger::warning('viaSocket queue failed', ['event' => $event, 'err' => $e->getMessage()], 'automation');
            } catch (Throwable $ignored) {
            }
            return false;
        }
    }

    /**
     * The JSON one event carries. Booking events re-read the booking (the emitted row may be partial).
     *
     * @return array<string, mixed>
     */
    public static function build(string $event, array $data): array
    {
        $names = self::EVENTS[$event] ?? [$event, $event];
        $out = [
            'event'    => $event,
            'event_ne' => $names[0],
            'event_en' => $names[1],
            'at'       => date('c'),
            'company'  => Settings::getString('company_name', 'S Hari Global'),
            'site'     => rtrim(appUrl(''), '/'),
        ];
        $pii = self::piiOn();

        $b = is_array($data['booking'] ?? null) ? $data['booking'] : null;
        if ($b !== null && ((int) ($b['id'] ?? 0) > 0 || (string) ($b['pnr'] ?? '') !== '')) {
            $out['booking'] = self::bookingPart($b, $pii);
        }
        foreach (['via', 'kind', 'reason'] as $k) {
            if (isset($data[$k]) && is_scalar($data[$k]) && (string) $data[$k] !== '') {
                $out[$k] = mb_substr((string) $data[$k], 0, 200);
            }
        }
        if (isset($data['schedule_id'])) {
            $trip = ['schedule_id' => (int) $data['schedule_id']];
            foreach (['route', 'date', 'delay_minutes', 'delay_note', 'remaining'] as $k) {
                if (isset($data[$k]) && is_scalar($data[$k])) {
                    $trip[$k] = is_int($data[$k]) ? $data[$k] : mb_substr((string) $data[$k], 0, 200);
                }
            }
            $out['trip'] = $trip;
        }
        if ($event === 'agent.registered') {
            $out['agent'] = ['admin_id' => (int) ($data['admin_id'] ?? 0)]
                + (isset($data['agent_code']) && is_scalar($data['agent_code']) ? ['agent_code' => (string) $data['agent_code']] : [])
                + ($pii ? ['name' => (string) ($data['full_name'] ?? ''), 'phone' => (string) ($data['phone'] ?? '')] : []);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private static function bookingPart(array $b, bool $pii): array
    {
        $row = null;
        try {
            $row = (int) ($b['id'] ?? 0) > 0
                ? Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $b['id']])
                : Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => (string) $b['pnr']]);
        } catch (Throwable $e) {
            $row = null;
        }
        $row ??= $b;
        $id = (int) ($row['id'] ?? 0);
        $part = [
            'pnr'          => (string) ($row['pnr'] ?? ''),
            'status'       => (string) ($row['status'] ?? ''),
            'total'        => round((float) ($row['total_amount'] ?? 0), 2),
            'currency'     => (string) ($row['currency'] ?? 'INR'),
            'pay_at_board' => (int) ($row['is_cod'] ?? 0) === 1,
            'source'       => (string) ($row['source'] ?? ''),
            'booked_at'    => (string) ($row['created_at'] ?? ''),
            'confirmed_at' => (string) ($row['confirmed_at'] ?? ''),
        ];
        if ($id > 0) {
            try {
                $leg = Database::fetch(
                    'SELECT bl.travel_date, bl.boarding_stop, bl.drop_stop, bl.boarding_time, bl.seat_count, r.from_city, r.to_city, r.dep_time, r.route_code
                       FROM booking_legs bl JOIN schedules s ON s.id = bl.schedule_id JOIN routes r ON r.id = s.route_id
                      WHERE bl.booking_id = :b ORDER BY bl.id LIMIT 1',
                    ['b' => $id]
                );
                if ($leg !== null) {
                    $part += [
                        'from'        => (string) $leg['from_city'],
                        'to'          => (string) $leg['to_city'],
                        'travel_date' => (string) $leg['travel_date'],
                        'departs'     => (string) ($leg['boarding_time'] ?: $leg['dep_time']),
                        'boarding'    => (string) ($leg['boarding_stop'] ?? ''),
                        'drop'        => (string) ($leg['drop_stop'] ?? ''),
                        'route_code'  => (string) ($leg['route_code'] ?? ''),
                    ];
                }
                $part['seats'] = array_map('strval', array_column(Database::fetchAll(
                    'SELECT seat_no FROM booking_seats WHERE booking_id = :b AND released_at IS NULL ORDER BY seat_no', ['b' => $id]), 'seat_no'));
                if ($pii) {
                    $part['passengers'] = array_map(static fn(array $p): string => (string) $p['full_name'], Database::fetchAll(
                        'SELECT full_name FROM booking_passengers WHERE booking_id = :b ORDER BY is_primary DESC, id', ['b' => $id]));
                }
            } catch (Throwable $e) {
                // the light part is still worth sending
            }
        }
        /* vs1b (owner "customer ko lagi ticket sending ko lagi matra"): a confirmed ticket carries its own keyed
           links (PDF + phone picture) and a ready message, so the viaSocket flow can send it to the customer. */
        if ($part['pnr'] !== '' && in_array($part['status'], ['confirmed', 'completed'], true)) {
            try {
                if (!class_exists('Ticket') && is_file(__DIR__ . '/ticket.php')) {
                    require_once __DIR__ . '/ticket.php';
                }
                if (class_exists('Ticket')) {
                    $part['ticket_pdf']   = Ticket::downloadUrl($part['pnr']);
                    $part['ticket_image'] = Ticket::imageUrl($part['pnr']);
                    $part['message'] = '🎫 ' . Settings::getString('company_name', 'S Hari Global') . ' — टिकट पक्का भयो · Ticket confirmed'
                        . "\nPNR: " . $part['pnr']
                        . (isset($part['from']) ? "\n" . $part['from'] . ' → ' . $part['to'] . ' · ' . $part['travel_date'] . ($part['departs'] !== '' ? ' ' . substr((string) $part['departs'], 0, 5) : '') : '')
                        . (!empty($part['seats']) ? "\nSeat: " . implode(', ', (array) $part['seats']) : '')
                        . "\nटिकट · Ticket: " . $part['ticket_pdf'];
                }
            } catch (Throwable $e) {
                // the ticket links are extra; the event still goes
            }
        }
        if ($pii) {
            $cc = preg_replace('/\D/', '', (string) ($row['contact_country_code'] ?? ''));
            $ph = preg_replace('/\D/', '', (string) ($row['contact_phone'] ?? ''));
            $part['phone'] = $ph !== '' ? ($cc !== '' ? '+' . $cc . ' ' : '') . $ph : '';
            $part['whatsapp'] = $ph !== '' && $cc !== '' ? $cc . $ph : '';   // digits for a WhatsApp / SMS step ('' = country not saved)
            $part['email'] = (string) ($row['contact_email'] ?? '');
        }
        return $part;
    }

    /* ---------------- send (cron/viasocket.php, the page's Test) ---------------- */

    /** @return array{0:int,1:string} HTTP code (0 = no answer) and a short error ('' = ok). */
    private static function post(string $url, string $json): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: SHari-viaSocket/1'];
        $key = self::key();
        if ($key !== '') {
            $headers[] = 'authkey: ' . $key;
        }
        if (is_callable(self::$transport)) {
            return (self::$transport)($url, $json, $headers);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
        ]);
        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
        }
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err  = $body === false ? curl_error($ch) : '';
        curl_close($ch);
        if ($err === '' && ($code < 200 || $code >= 300)) {
            $err = 'HTTP ' . $code . ($body !== false && $body !== '' ? ': ' . mb_substr(trim(strip_tags((string) $body)), 0, 120) : '');
        }
        return [$code, $err];
    }

    /**
     * Send what is due (oldest first). A row is claimed before its POST, so two crons never send it twice.
     *
     * @return array{sent:int, retry:int, failed:int, skipped:int}
     */
    public static function flush(int $max = 40): array
    {
        $r = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'skipped' => 0];
        $rows = Database::fetchAll(
            "SELECT * FROM hook_outbox WHERE target = :t AND status IN ('pending', 'sending') AND next_at <= NOW() ORDER BY id LIMIT " . max(1, min(200, $max)),
            ['t' => self::TARGET]
        );
        $url = self::url();
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            /* claim: 'sending' for 10 minutes - a cron killed mid-send leaves it to be tried again then */
            $won = Database::query(
                "UPDATE hook_outbox SET status = 'sending', next_at = NOW() + INTERVAL 10 MINUTE
                  WHERE id = :i AND status IN ('pending', 'sending') AND next_at <= NOW()", ['i' => $id]
            )->rowCount() > 0;
            if (!$won) {
                continue;
            }
            if (!Settings::getBool('viasocket_on', false) || $url === '') {
                Database::update('hook_outbox', ['status' => 'skipped', 'last_error' => 'viaSocket off / no URL when it was due'], 'id = :i', ['i' => $id]);
                $r['skipped']++;
                continue;
            }
            [$code, $err] = self::post($url, (string) $row['payload']);
            $tries = (int) $row['tries'] + 1;
            if ($err === '') {
                Database::query("UPDATE hook_outbox SET status = 'sent', tries = :t, last_code = :c, last_error = NULL, sent_at = NOW() WHERE id = :i",
                    ['t' => $tries, 'c' => $code, 'i' => $id]);
                $r['sent']++;
                continue;
            }
            $wait = self::BACKOFF_M[$tries - 1] ?? null;
            $permanent = $code >= 400 && $code < 500 && !in_array($code, [408, 409, 425, 429], true);
            if ($wait === null || $permanent) {
                Database::query("UPDATE hook_outbox SET status = 'failed', tries = :t, last_code = :c, last_error = :e WHERE id = :i",
                    ['t' => $tries, 'c' => $code ?: null, 'e' => mb_substr($err, 0, 255), 'i' => $id]);
                $r['failed']++;
            } else {
                Database::query("UPDATE hook_outbox SET status = 'pending', tries = :t, last_code = :c, last_error = :e, next_at = NOW() + INTERVAL " . (int) $wait . ' MINUTE WHERE id = :i',
                    ['t' => $tries, 'c' => $code ?: null, 'e' => mb_substr($err, 0, 255), 'i' => $id]);
                $r['retry']++;
            }
        }
        return $r;
    }

    /** Old rows out (sent / failed / skipped after KEEP_DAYS). */
    public static function prune(): int
    {
        return Database::query(
            "DELETE FROM hook_outbox WHERE status IN ('sent', 'failed', 'skipped') AND created_at < NOW() - INTERVAL " . self::KEEP_DAYS . ' DAY LIMIT 1000'
        )->rowCount();
    }

    /** The page's "Test": one sample event, sent now (not queued). @return array{0:int,1:string} */
    public static function test(string $url = ''): array
    {
        $url = $url !== '' ? $url : self::url();
        if (!self::validUrl($url)) {
            return [0, 'URL मिलेन - https://flow.sokt.io/... वा https://...viasocket.com/... हुनुपर्छ · not a viaSocket https URL'];
        }
        $json = json_encode([
            'event'    => 'test.ping',
            'event_ne' => 'परीक्षण',
            'event_en' => 'Test',
            'at'       => date('c'),
            'company'  => Settings::getString('company_name', 'S Hari Global'),
            'site'     => rtrim(appUrl(''), '/'),
            'booking'  => ['pnr' => 'SHG-TEST-0001', 'status' => 'confirmed', 'total' => 2200, 'currency' => 'INR', 'from' => 'Nepalgunj', 'to' => 'Surat',
                           'travel_date' => date('Y-m-d', strtotime('+3 days')), 'seats' => ['L12'], 'passengers' => ['Test Passenger'], 'phone' => '+977 9800000000'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        return self::post($url, $json);
    }

    /** Re-send every 'failed' row (the page's Retry). */
    public static function retryFailed(): int
    {
        return Database::query(
            "UPDATE hook_outbox SET status = 'pending', tries = 0, next_at = NOW(), last_error = NULL WHERE target = :t AND status = 'failed'",
            ['t' => self::TARGET]
        )->rowCount();
    }

    /** @return array{pending:int, sent24:int, failed24:int} */
    public static function counts(): array
    {
        try {
            $row = Database::fetch(
                "SELECT SUM(status IN ('pending', 'sending')) AS p,
                        SUM(status = 'sent' AND sent_at >= NOW() - INTERVAL 1 DAY) AS s,
                        SUM(status = 'failed' AND created_at >= NOW() - INTERVAL 1 DAY) AS f
                   FROM hook_outbox WHERE target = :t", ['t' => self::TARGET]
            ) ?? [];
            return ['pending' => (int) ($row['p'] ?? 0), 'sent24' => (int) ($row['s'] ?? 0), 'failed24' => (int) ($row['f'] ?? 0)];
        } catch (Throwable $e) {
            return ['pending' => 0, 'sent24' => 0, 'failed24' => 0];
        }
    }

    /** Is the outbox table there (migration applied)? */
    public static function ready(): bool
    {
        try {
            Database::scalar('SELECT 1 FROM hook_outbox LIMIT 1', [], 0);
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
