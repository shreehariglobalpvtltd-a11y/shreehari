<?php
/**
 * =====================================================================
 *  Notify — email and WhatsApp delivery.
 *
 *  Two channels, both provider-agnostic and both safe to call even when
 *  nothing is configured (they degrade to a no-op or a click-to-chat
 *  link rather than throwing).
 *
 *   Email    : native SMTP over fsockopen — no PHPMailer, no Composer.
 *               Falls back to PHP mail() when SMTP is not configured.
 *   WhatsApp : returns a wa.me click-to-chat link by default; if a
 *               Cloud API token is set in settings it posts through it.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

// Ticket::downloadUrl() builds the signed ticket links this class puts in
// messages (§25), so it is a hard dependency rather than something every
// caller must remember. cron/reminders.php loads notify.php WITHOUT
// ticket.php, and a missing class there would silently kill trip reminders.
require_once __DIR__ . '/ticket.php';

// Calendar builds the .ics attachment bookingConfirmed() emails carry —
// same reasoning: a hard dependency here, so no caller can miss it.
require_once __DIR__ . '/calendar.php';

final class Notify
{
    /**
     * Every whatsapp() outcome of THIS request, oldest first (6 Sep 2026).
     * bookingConfirmed() returns void and runs inside the EventBus fan-out,
     * so a caller that needs to know whether the passenger's ticket actually
     * went (Quick Ticket's desk screen) reads it back from here. Never
     * persisted; a request-scoped journal only.
     *
     * @var list<array{to: string, ok: bool, link: ?string, driver: string, reason: string}>
     */
    private static array $journal = [];

    /**
     * Why the provider refused the LAST send, in the provider's own words.
     * whatsappCloudApi() returns a bool, so until 19 Sep 2026 Meta's reason
     * ("template name (x) does not exist in hi") was thrown away and the
     * ledger said only "provider refused the send" - 60 refused tickets in a
     * day with nothing on any screen saying why. Reset before each attempt.
     */
    private static string $lastProviderError = '';

    /** @return list<array{to: string, ok: bool, link: ?string, driver: string, reason: string}> */
    /** Did the most recent whatsapp() call short-circuit on the idempotency guard? */
    private static function lastSendSuppressed(): bool
    {
        $last = self::$journal !== [] ? self::$journal[count(self::$journal) - 1] : null;
        return $last !== null && (string) ($last['reason'] ?? '') === 'idempotent';
    }

    public static function whatsappJournal(): array
    {
        return self::$journal;
    }

    /** Why a send was held by the staging / test kill switch (av1): the row's error text. */
    public const SEND_DISABLED_WHY = 'SHG_SEND_DISABLED: sending is switched off on this server (staging / test) - not sent';

    /**
     * 3 Dec 2026 (av1, staging): config.php may define('SHG_SEND_DISABLED', true) - then no
     * WhatsApp / SMS provider is called from here; the send is held as one 'skipped' row.
     * Absent (live) = false = every path exactly as before.
     */
    private static function sendKilled(): bool
    {
        return defined('SHG_SEND_DISABLED') && SHG_SEND_DISABLED === true;
    }

    /**
     * The international digits (no "+") a booking's contact number resolves
     * to for WhatsApp — the same resolution every send uses, so a screen can
     * print "+9779812345678" before or without sending.
     */
    public static function whatsappNumberFor(array $booking): string
    {
        return self::intlDigits((string) ($booking['contact_phone'] ?? ''), self::countryHint($booking));
    }

    /* =================================================================
     *  Email
     * ================================================================= */

    /**
     * Send an HTML email. Returns true on apparent success.
     *
     * Never throws — a mail failure is logged and swallowed so it can
     * never break a booking.
     *
     * @param list<array{name: string, mime: string, data: string}> $attachments
     *        raw file bytes to attach (.ics, PDF). Only the SMTP path can
     *        carry them; the mail() fallback sends the body without them.
     */
    public static function email(string $toEmail, string $subject, string $htmlBody, string $textBody = '', array $attachments = []): bool
    {
        if (!Settings::getBool('email_enabled', true)) {
            return false;
        }

        $toEmail = Security::email($toEmail);
        if ($toEmail === '') {
            return false;
        }

        /* 4 Oct 2026: Brevo HTTPS API first when a key is set (the SMTP
           login had been refusing every send with 535). Any refusal
           falls through to SMTP / mail() exactly as before. */
        $brevo = self::brevoKey();
        if ($brevo !== '') {
            try {
                if (self::brevoSend($brevo, $toEmail, $subject, $htmlBody, $textBody, $attachments)) {
                    return true;
                }
            } catch (Throwable $e) {
                Logger::error('Brevo API error: ' . $e->getMessage(), ['to' => $toEmail], 'mail');
            }
        }

        $host = Settings::getString('smtp_host', '');

        try {
            if ($host !== '') {
                return self::smtpSend($toEmail, $subject, $htmlBody, $textBody, $attachments);
            }
            return self::mailSend($toEmail, $subject, $htmlBody);
        } catch (Throwable $e) {
            Logger::error('Email send failed: ' . $e->getMessage(), ['to' => $toEmail], 'mail');
            return false;
        }
    }

    /**
     * Brevo transactional-email API key (4 Oct 2026): env BREVO_API_KEY,
     * then ROOT/.env, then the settings row brevo_api_key. Empty = not used.
     */
    private static function brevoKey(): string
    {
        $v = getenv('BREVO_API_KEY');
        if (is_string($v) && trim($v) !== '') {
            return trim($v);
        }
        $env = ROOT_PATH . '/.env';
        if (is_readable($env)) {
            foreach ((array) @file($env, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (preg_match('/^\s*BREVO_API_KEY\s*=\s*"?([^"\s]+)"?\s*$/', (string) $line, $m)) {
                    return $m[1];
                }
            }
        }
        return trim(Settings::getString('brevo_api_key', ''));
    }

    /**
     * Send through Brevo's HTTPS API (POST /v3/smtp/email). Works where the
     * SMTP login does not; attachments travel base64. The sender must be a
     * verified sender in Brevo (company_email). Returns false on any refusal
     * so email() can still try SMTP.
     */
    private static function brevoSend(string $key, string $to, string $subject, string $htmlBody, string $textBody, array $attachments): bool
    {
        if (!function_exists('curl_init')) {
            return false;
        }
        $payload = [
            'sender'      => [
                'name'  => Settings::getString('mail_from_name', APP_NAME),
                'email' => Settings::getString('company_email', 'no-reply@' . self::domain()),
            ],
            'to'          => [['email' => $to]],
            'subject'     => $subject,
            'htmlContent' => $htmlBody,
        ];
        if (trim($textBody) !== '') {
            $payload['textContent'] = $textBody;
        }
        foreach ($attachments as $a) {
            if (isset($a['name'], $a['data']) && (string) $a['data'] !== '') {
                $payload['attachment'][] = ['name' => (string) $a['name'], 'content' => base64_encode((string) $a['data'])];
            }
        }
        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,   // one fixed address to authorise in Brevo
            CURLOPT_HTTPHEADER     => ['api-key: ' . $key, 'accept: application/json', 'content-type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $raw  = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = $raw === false ? curl_error($ch) : '';
        curl_close($ch);
        if ($http >= 200 && $http < 300) {
            Logger::info('Email sent via Brevo API', ['to' => $to, 'subject' => mb_substr($subject, 0, 80)], 'mail');
            return true;
        }
        $j = json_decode(is_string($raw) ? $raw : '', true);
        Logger::error('Brevo API send failed', [
            'to'   => $to,
            'http' => $http,
            'code' => is_array($j) ? (string) ($j['code'] ?? '') : '',
            'msg'  => mb_substr(is_array($j) ? (string) ($j['message'] ?? '') : ($err !== '' ? $err : (string) $raw), 0, 200),
        ], 'mail');
        return false;
    }

    private static function mailSend(string $to, string $subject, string $htmlBody): bool
    {
        $fromName  = Settings::getString('mail_from_name', APP_NAME);
        $fromEmail = Settings::getString('company_email', 'no-reply@' . self::domain());

        $headers  = 'MIME-Version: 1.0' . "\r\n";
        $headers .= 'Content-Type: text/html; charset=UTF-8' . "\r\n";
        $headers .= 'From: ' . self::encodeHeader($fromName) . ' <' . $fromEmail . '>' . "\r\n";
        $headers .= 'Reply-To: ' . $fromEmail . "\r\n";

        return @mail($to, self::encodeHeader($subject), $htmlBody, $headers);
    }

    /**
     * Minimal SMTP client (AUTH LOGIN, STARTTLS or implicit SSL).
     */
    private static function smtpSend(string $to, string $subject, string $htmlBody, string $textBody, array $attachments = []): bool
    {
        $host   = Settings::getString('smtp_host', '');
        $port   = Settings::getInt('smtp_port', 587);
        $user   = Settings::getString('smtp_user', '');
        $pass   = Settings::getString('smtp_pass', '');
        $secure = Settings::getString('smtp_secure', 'tls');
        $fromName  = Settings::getString('mail_from_name', APP_NAME);
        $fromEmail = $user !== '' ? $user : Settings::getString('company_email', 'no-reply@' . self::domain());

        $transport = $secure === 'ssl' ? 'ssl://' : '';
        $socket = @fsockopen($transport . $host, $port, $errno, $errstr, 15);

        if ($socket === false) {
            Logger::error("SMTP connect failed: $errstr ($errno)", ['host' => $host], 'mail');
            return false;
        }

        $read = static function () use ($socket): string {
            $data = '';
            while (($line = fgets($socket, 515)) !== false) {
                $data .= $line;
                if (isset($line[3]) && $line[3] === ' ') {
                    break;
                }
            }
            return $data;
        };
        $write = static function (string $cmd) use ($socket): void {
            fputs($socket, $cmd . "\r\n");
        };

        $read();
        $write('EHLO ' . self::domain());
        $read();

        if ($secure === 'tls') {
            $write('STARTTLS');
            $read();
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($socket);
                return false;
            }
            $write('EHLO ' . self::domain());
            $read();
        }

        if ($user !== '') {
            $write('AUTH LOGIN');
            $read();
            $write(base64_encode($user));
            $read();
            $write(base64_encode($pass));
            $authResp = $read();
            if (!str_starts_with(trim($authResp), '235')) {
                Logger::error('SMTP auth failed', ['resp' => trim($authResp)], 'mail');
                fclose($socket);
                return false;
            }
        }

        $write('MAIL FROM:<' . $fromEmail . '>');
        $read();
        $write('RCPT TO:<' . $to . '>');
        $read();
        $write('DATA');
        $read();

        $boundary = 'shg' . bin2hex(random_bytes(8));
        $message  = 'From: ' . self::encodeHeader($fromName) . ' <' . $fromEmail . '>' . "\r\n";
        $message .= 'To: <' . $to . '>' . "\r\n";
        $message .= 'Subject: ' . self::encodeHeader($subject) . "\r\n";
        $message .= 'MIME-Version: 1.0' . "\r\n";

        // The text+html pair always travels as multipart/alternative; with
        // attachments that whole pair becomes the first part of an outer
        // multipart/mixed envelope.
        $mixedBoundary = 'shgmix' . bin2hex(random_bytes(8));
        if ($attachments !== []) {
            $message .= 'Content-Type: multipart/mixed; boundary="' . $mixedBoundary . '"' . "\r\n\r\n";
            $message .= '--' . $mixedBoundary . "\r\n";
        }
        $message .= 'Content-Type: multipart/alternative; boundary="' . $boundary . '"' . "\r\n\r\n";

        // Both body parts are base64-encoded: wrapEmail() emits the whole HTML
        // document as one ~2 KB line, which violates SMTP's 998-octet line
        // limit (some MTAs wrap or reject it), and the bodies carry raw UTF-8
        // (₹, emoji, Devanagari) with no 8BITMIME negotiated. base64 with
        // 76-char chunks fixes both, and matches the attachment parts below.
        $plain = $textBody !== '' ? $textBody : strip_tags($htmlBody);
        $message .= '--' . $boundary . "\r\n";
        $message .= 'Content-Type: text/plain; charset=UTF-8' . "\r\n";
        $message .= 'Content-Transfer-Encoding: base64' . "\r\n\r\n";
        $message .= chunk_split(base64_encode($plain), 76, "\r\n") . "\r\n";

        $message .= '--' . $boundary . "\r\n";
        $message .= 'Content-Type: text/html; charset=UTF-8' . "\r\n";
        $message .= 'Content-Transfer-Encoding: base64' . "\r\n\r\n";
        $message .= chunk_split(base64_encode($htmlBody), 76, "\r\n") . "\r\n";
        $message .= '--' . $boundary . '--' . "\r\n";

        foreach ($attachments as $att) {
            $name = preg_replace('/[^\w.\- ]/', '_', (string) ($att['name'] ?? 'file')) ?: 'file';
            $mime = (string) ($att['mime'] ?? 'application/octet-stream');
            $data = (string) ($att['data'] ?? '');
            if ($data === '') {
                continue;
            }
            $message .= '--' . $mixedBoundary . "\r\n";
            $message .= 'Content-Type: ' . $mime . '; name="' . $name . '"' . "\r\n";
            $message .= 'Content-Transfer-Encoding: base64' . "\r\n";
            $message .= 'Content-Disposition: attachment; filename="' . $name . '"' . "\r\n\r\n";
            $message .= chunk_split(base64_encode($data), 76, "\r\n") . "\r\n";
        }
        if ($attachments !== []) {
            $message .= '--' . $mixedBoundary . '--' . "\r\n";
        }

        // Dot-stuffing so a line that is just "." cannot end DATA early.
        $message = preg_replace('/^\./m', '..', $message) ?? $message;

        $write($message . "\r\n.");
        $finalResp = $read();

        $write('QUIT');
        fclose($socket);

        return str_starts_with(trim($finalResp), '250');
    }

    private static function encodeHeader(string $text): string
    {
        if (preg_match('/[^\x20-\x7E]/', $text)) {
            return '=?UTF-8?B?' . base64_encode($text) . '?=';
        }
        return $text;
    }

    private static function domain(): string
    {
        $host = parse_url(APP_URL, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? $host : 'localhost';
    }


    /* =================================================================
     *  WhatsApp
     * ================================================================= */

    /**
     * Deliver a WhatsApp message, optionally with a media attachment
     * (e.g. the ticket PDF, passed as a public URL the provider fetches).
     *
     * When a driver (Twilio or the Meta Cloud API) is configured it is used
     * and true/false is returned. Otherwise a wa.me click-to-chat URL is
     * returned as a string so the caller (admin panel) can open it in one
     * tap.
     *
     * @param string      $phone       number in any format; a country code is
     *                                 added when the number is a bare local one
     * @param string      $message     the text / caption
     * @param string|null $mediaUrl    public URL of a file to attach (PDF, image)
     * @param string|null $countryHint 'NP'/'IN' to resolve a bare 10-digit
     *                                 number to the right country (else the
     *                                 configured default is used)
     * @param array<string,string> $templateVars variables for the approved
     *                                 WhatsApp template; used only when
     *                                 twilio_content_sid is set, otherwise the
     *                                 free-form $message is sent as before
     * @return bool|string true/false for API delivery, or a wa.me URL
     */
    public static function whatsapp(string $phone, string $message, ?string $mediaUrl = null, ?string $countryHint = null, array $templateVars = [], ?int $bookingId = null, array $meta = []): bool|string
    {
        $driver = Settings::getString('whatsapp_driver', 'click_to_chat');
        /* 19 Nov 2026 (i1, u7 LG-1): a login code to a bare 10-digit number with
           no hint takes the country of the record that owns the number (staff
           profile, customer account, the number that wrote to us) - a Nepal
           98xxxxxxxx code must never go to +91 or onto the auth template there. */
        if (($countryHint === null || trim($countryHint) === '')
            && in_array((string) ($meta['purpose'] ?? ''), ['otp', 'login', 'auth'], true)) {
            $countryHint = self::otpCountry($phone);
        }
        $number = self::intlDigits($phone, $countryHint);
        $paused = false;
        $ref    = null;   // Twilio message SID, filled by whatsappTwilio()

        if ($number === '') {
            self::$journal[] = ['to' => '', 'ok' => false, 'link' => null, 'driver' => $driver, 'reason' => 'number'];
            self::logMessage('whatsapp', (string) $phone, $message, 'skipped', [
                'provider' => $driver, 'bookingId' => $bookingId,
                'error'    => 'no usable phone number on the booking',
            ] + $meta);
            return false;
        }

        // av1: the staging / test kill switch - held like the daily cap below, never a provider call.
        // click_to_chat makes no HTTP call (it only builds a wa.me link), so it keeps working on staging.
        if (self::sendKilled() && $driver !== 'click_to_chat') {
            self::$journal[] = ['to' => $number, 'ok' => false, 'link' => null, 'driver' => $driver, 'reason' => 'send_disabled'];
            self::logMessage('whatsapp', $number, $message, 'skipped', [
                'provider' => $driver, 'bookingId' => $bookingId, 'error' => self::SEND_DISABLED_WHY,
            ] + $meta);
            return false;
        }

        /* 16 Nov 2026 (P6-11e): the office's ceiling on ALL WhatsApp a day
           (wa_global_daily_cap, 0 = none - the default). At the ceiling only
           an offer / campaign / broadcast / good-morning waits for tomorrow
           (WaRoute::capBlockable); a ticket, a code, a bot reply, an office
           alert or a trip update is never held. Never allowed to break a send. */
        $capWhy = '';
        try {
            require_once __DIR__ . '/waroute.php';
            $capWhy = WaRoute::capRefusal((string) ($meta['purpose'] ?? ''));
        } catch (Throwable $ignored) {
            $capWhy = '';
        }
        if ($capWhy !== '') {
            self::$journal[] = ['to' => $number, 'ok' => false, 'link' => null, 'driver' => $driver, 'reason' => 'daily_cap'];
            self::logMessage('whatsapp', $number, $message, 'skipped', [
                'provider' => $driver, 'bookingId' => $bookingId, 'error' => $capWhy,
            ] + $meta);
            return false;
        }

        /* Idempotency guard (21 Sep 2026): a confirmed booking must never
           be handed the same ticket twice. bookingConfirmed() runs inside
           the EventBus fan-out, so if a payment webhook re-fires (Razorpay
           duplicate delivery) or an admin presses "Resend WhatsApp ticket"
           on a booking whose confirmation went out cleanly, this returns
           the earlier success without touching the driver again. Applies
           ONLY to purpose=ticket: staff tools (agent statements, reminders)
           deliberately re-send.

           1 Oct 2026 (R3f, G1): the manual Resend button (resendTicketWhatsApp,
           purpose=ticket_resend) and every "your ticket CHANGED" notice
           (ticketChanged, purpose=ticket_update) used to pass purpose=ticket
           too, so once the first ticket had gone out every correction notice
           and every resend was silently swallowed here while the caller
           audited "sent". They now carry their own purposes and are never
           guarded; cron/whatsapp-retry.php knows the new purposes as well.
           Should the guard ever fire for one of them, the journal entry below
           (reason 'idempotent') is what they read back to report
           'suppressed' instead of claiming delivery. */
        if (($meta['purpose'] ?? '') === 'ticket' && $bookingId && (int) $bookingId > 0) {
            try {
                $prior = Database::fetch(
                    "SELECT status FROM message_logs
                      WHERE channel = 'whatsapp' AND booking_id = :b
                        AND (purpose IS NULL OR purpose = 'ticket')
                      ORDER BY id DESC LIMIT 1",
                    ['b' => (int) $bookingId]
                );
                if ($prior !== null && ($prior['status'] ?? '') === 'sent') {
                    self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => $driver, 'reason' => 'idempotent'];
                    return true;
                }
            } catch (Throwable $ignored) {
                // Idempotency is a guard, not a hard requirement — if the
                // check itself falls over (missing `purpose` column on an
                // older DB, or a transient MySQL hiccup) fall through to
                // the normal send path and let the driver do its work.
            }
        }

        /* 9 Oct 2026 (owner: "sabai kaam jaha badi jaso Meta ko direct free
           API use garos") — includes/waroute.php. The Meta number answers for
           free inside this number's 24 h window (our own webhook record), and
           carries templates while wa_meta_templates_on. Only when neither
           applies does the paid AiSensy template below go out. Never allowed
           to break a send: any exception falls through to the old ladder. */
        $freeTried = false;   // the Meta number's free reply was tried (and did not go) - the Cloud fallback skips it
        $tplTried  = '';      // 19 Nov 2026 (WA-1): the Meta template already sent (and refused) for this message
        try {
            require_once __DIR__ . '/waroute.php';
            $purpose = (string) ($meta['purpose'] ?? 'message');
            $free = WaRoute::freeFirst($number, $message, $mediaUrl, $purpose,
                ['bookingId' => $bookingId] + array_intersect_key($meta, ['admin_id' => 1, 'agent_admin_id' => 1]));
            if ($free === null && trim($message) !== '' && WaRoute::metaOn() && WaRoute::metaWindowOpen($number)) {
                $freeTried = true;
            }
            if ($free !== null && $free['success']) {
                self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'cloud_api', 'reason' => 'meta_free', 'ref' => $free['message_id']];
                self::metaTicketRecorded($bookingId, $purpose, $number, 'meta free', (string) $free['message_id']);
                // 10 Oct 2026: the change buttons follow a free ticket (includes/waedit.php).
                if ($bookingId !== null && $bookingId > 0 && in_array($purpose, ['ticket', 'ticket_resend', 'ticket_update'], true)) {
                    try {
                        require_once __DIR__ . '/waedit.php';
                        WaEdit::afterTicket((int) $bookingId, $number, true);   // sent by the routing cron within a minute
                    } catch (Throwable $e) {
                        Logger::warning('ticket buttons hook failed: ' . $e->getMessage(), [], 'whatsapp');
                    }
                }
                return true;
            }
            /* 19 Nov 2026 (WA-2): the template comes from the registry
               (includes/watplmeta.php). A caller may hand the exact one in
               $meta['meta_tpl'] (WaTplMeta::forPurpose: pay request, trip
               reminder, ticket changed, ...); a ticket uses the first READY
               of [whatsapp_template_name, shg_ticket_v2]. */
            /* 29 Nov 2026 (owner: "jun sasto hunchha tei"): a ticket outside the
               window goes on the CHEAPER working sender (WaRoute::cheaper). When
               that is AiSensy it goes there first; if AiSensy fails, the Meta
               template below still runs - the other sender is the fallback. */
            if (in_array($purpose, ['ticket', 'ticket_resend', 'ticket_update'], true) && $bookingId !== null && $bookingId > 0
                && !WaRoute::metaWindowOpen($number)) {
                $pick = WaRoute::cheaper($number, Settings::getString('whatsapp_template_name', 'shg_ticket_image') ?: 'shg_ticket_image');
                if ($pick['pick'] === 'aisensy' && self::aisensyCheaperTicket($number, $message, (int) $bookingId, $meta, $pick['why'])) {
                    return true;
                }
            }
            $spec = null;
            if (WaRoute::metaTemplatesOn()) {
                require_once __DIR__ . '/watplmeta.php';
                if (isset($meta['meta_tpl']) && is_array($meta['meta_tpl']) && (string) ($meta['meta_tpl']['name'] ?? '') !== '') {
                    $spec = $meta['meta_tpl'];
                } elseif ($templateVars !== [] && in_array($purpose, ['ticket', 'ticket_update', 'ticket_resend', 'ticket_alt'], true)) {
                    $tv = $templateVars;
                    if (!isset($tv['7']) && $mediaUrl !== null && $mediaUrl !== '') {
                        $tv['7'] = $mediaUrl;
                    }
                    $spec = WaTplMeta::forPurpose($purpose, ['vars' => $tv]);
                }
            }
            if ($spec !== null) {
                WaRoute::$lastTemplate = null;
                $hdrArr = (array) ($spec['header'] ?? []);
                $mt = WaRoute::metaTemplate($number, (string) $spec['name'], (string) ($spec['lang'] ?? 'en'),
                    array_values(array_map('strval', (array) ($spec['vars'] ?? []))), isset($hdrArr['image']) ? (string) $hdrArr['image'] : null, $purpose,
                    ['bookingId' => $bookingId, 'header' => $hdrArr, 'buttons' => (array) ($spec['buttons'] ?? [])]);
                if ($mt !== null) {
                    self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'cloud_api', 'reason' => 'meta_template', 'ref' => $mt['message_id']];
                    self::metaTicketRecorded($bookingId, $purpose, $number, 'meta template', (string) $mt['message_id']);
                    return true;
                }
                /* WA-1: it went to Meta and was refused - the Cloud API driver
                   below must not build and send the same template again. */
                if (WaRoute::$lastTemplate !== null) {
                    $tplTried = (string) $spec['name'];
                }
            }
            /* 1 Dec 2026 (npsave1 review): a Nepal customer's reminder / trip update / offer outside the free
               window is HELD, not failed - one 'skipped' row, so no office "WhatsApp failed" alert and no outbox
               row that would go out stale days later. It still goes free the moment the window is open
               (freeFirst above, TripNotify::retryMissed). Tickets, money, cancel and codes never stop here. */
            if ($tplTried === '' && !WaRoute::metaWindowOpen($number)) {
                $npWhy = WaRoute::nepalRefusal($number, $spec !== null ? (string) $spec['name'] : '', $purpose);
                if ($npWhy !== '') {
                    self::$journal[] = ['to' => $number, 'ok' => false, 'link' => null, 'driver' => $driver, 'reason' => 'nepal_saver'];
                    self::logMessage('whatsapp', $number, $message, 'skipped', [
                        'provider' => $driver, 'bookingId' => $bookingId, 'error' => $npWhy,
                    ] + $meta);
                    return false;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('WaRoute meta-first failed: ' . $e->getMessage(), ['to' => $number], 'whatsapp');
        }

        /* 15 Nov 2026 (owner: "WhatsApp OTP strong"): a login / one-time code that no free
           window carried goes on our own approved Meta AUTHENTICATION template
           (includes/waauthotp.php) - it reaches the number any time. Inert until approved. */
        try {
            require_once __DIR__ . '/waauthotp.php';
            $ao = WaAuthOtp::sendFromText($number, $message, (string) ($meta['purpose'] ?? ''));
            if ($ao !== null && $ao['success']) {
                self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'cloud_api', 'reason' => 'meta_auth_template', 'ref' => $ao['message_id']];
                return true;
            }
        } catch (Throwable $e) {
            Logger::warning('auth template send failed: ' . $e->getMessage(), [], 'whatsapp');
        }

        // 5 Oct 2026: AiSensy is the ticket sender while aisensy_mode = always.
        if (in_array((string) ($meta['purpose'] ?? ''), ['ticket', 'ticket_update'], true) && $bookingId !== null && $bookingId > 0) {
            $ais = self::whatsappAiSensyTicket($number, $message, (int) $bookingId, $meta);
            if ($ais === true) {
                self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'aisensy', 'reason' => ''];
                return true;
            }
            if ($ais === false) {
                // 30 Oct 2026: AiSensy refused it - the official Cloud API number carries it (includes/wasend.php).
                $cf = self::cloudFallback($driver, $number, $message, $mediaUrl, $templateVars, $bookingId, $meta, $freeTried);
                if ($cf !== null) {
                    return $cf;
                }
                $link = whatsappLink($number, $message);
                self::$journal[] = ['to' => $number, 'ok' => false, 'link' => $link, 'driver' => 'aisensy', 'reason' => 'fallback'];
                return $link;
            }
        }

        if ($driver === 'twilio') {
            $sid   = Settings::getString('twilio_account_sid', '');
            $token = Settings::getString('twilio_auth_token', '');
            $from  = Settings::getString('twilio_whatsapp_from', '');

            if ($sid !== '' && $token !== '' && $from !== '') {
                /* Sender breaker (7 Sep 2026): while Twilio refuses the whole
                   ACCOUNT (Trust Hub KYC pending, wrong credentials, account
                   suspended) every send would still cost a ~300 ms round
                   trip and a 401 in the log — inside the QuickBot sale, on
                   the passenger's clock. After one such refusal the sender is
                   paused for TWILIO_PAUSE_SEC and messages go straight to the
                   click-to-chat fallback; it retries by itself when the pause
                   lapses, so an approved KYC is picked up within minutes with
                   nothing to configure. Per-message errors (bad number,
                   sandbox not joined) never trip it. */
                if (self::twilioPause() !== null) {
                    $paused = true;
                } elseif (self::whatsappTwilio($number, $message, $mediaUrl, $sid, $token, $from, $templateVars, $ref, isset($meta['content_sid']) ? (string) $meta['content_sid'] : null)) {
                    self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'twilio', 'reason' => ''];
                    // "accepted", not "delivered": WhatsApp decides later and
                    // api/twilio-status.php flips this row to failed when it
                    // does. provider_ref is the Twilio message SID — the key
                    // that callback matches on, so it must be stored here.
                    self::logMessage('whatsapp', $number, $message, 'sent', [
                        'provider' => 'twilio', 'bookingId' => $bookingId, 'sid' => (string) $ref,
                    ] + $meta);
                    return true;
                }
                // Delivery failed — fall through to the click-to-chat link
                // below rather than dropping the ticket silently. This is not
                // hypothetical: a Twilio TRIAL account rejects both the media
                // attachment ("trial accounts have limited parameter access")
                // and the plain Body (21654 "ContentSid Required"), so every
                // confirmation would vanish with only a log line. The exact
                // provider error is already logged by whatsappTwilio().
            }
        } elseif ($driver === 'cloud_api') {
            // 18 Sep 2026: credentials resolve env -> settings in whatsapp/config.php.
            require_once ROOT_PATH . '/whatsapp/api.php';
            $token   = META_ACCESS_TOKEN;
            $phoneId = META_PHONE_NUMBER_ID;

            if ($token !== '' && $phoneId !== '') {
                self::$lastProviderError = '';
                if (self::whatsappCloudApi($number, $message, $token, $phoneId, $mediaUrl, $templateVars, (string) ($meta['media_type'] ?? ''), $ref, (string) ($meta['template_name'] ?? ''), (string) ($meta['template_lang'] ?? 'en'), $tplTried !== '')) {
                    // 'ref' = the wamid: WaQueue::afterNotify stores it, so a later webhook failure (131047) finds the row.
                    self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'cloud_api', 'reason' => '', 'ref' => (string) $ref];
                    // provider_ref = Meta's wamid, the key whatsapp/webhook.php
                    // matches delivery statuses on (same role as the Twilio SID).
                    self::logMessage('whatsapp', $number, $message, 'sent', [
                        'provider' => 'cloud_api', 'bookingId' => $bookingId, 'sid' => (string) $ref,
                    ] + $meta);
                    return true;
                }
                // Same reasoning as the Twilio branch above.
            }
        } elseif ($driver === 'gupshup') {
            // 21 Sep 2026: Gupshup BSP driver. Credentials resolve env ->
            // settings in whatsapp/gupshup.php (GUPSHUP_API_KEY / _APP_NAME /
            // _SOURCE_NUMBER). The Meta Cloud API path is kept live as the
            // rollback driver — flipping whatsapp_driver back to 'cloud_api'
            // is all it takes.
            require_once ROOT_PATH . '/whatsapp/gupshup.php';
            if (GUPSHUP_API_KEY !== '' && GUPSHUP_SOURCE_NUMBER !== '') {
                self::$lastProviderError = '';
                if (self::whatsappGupshup($number, $message, $mediaUrl, $templateVars, (string) ($meta['media_type'] ?? ''), $ref, (string) ($meta['template_name'] ?? ''))) {
                    self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'gupshup', 'reason' => ''];
                    // provider_ref = Gupshup messageId, the key
                    // whatsapp/gupshup-webhook.php matches delivery statuses
                    // on (same role as the wamid and Twilio SID).
                    self::logMessage('whatsapp', $number, $message, 'sent', [
                        'provider' => 'gupshup', 'bookingId' => $bookingId, 'sid' => (string) $ref,
                    ] + $meta);
                    return true;
                }
                // Same reasoning as the Twilio / Cloud API branches above:
                // fall through to the click-to-chat link so the ticket is
                // never lost silently.
            }
        } elseif ($driver === 'aisensy') {
            /* 5 Oct 2026 (owner: "only AiSensy default, tesle nai kam garx"):
               the AiSensy number is the one WhatsApp sender that delivers -
               Meta refuses everything (131042), Twilio is dead (63112). Every
               message goes out as the full text inside a 24 h window, else on
               an approved template (AiSensyAPI::sendAny). */
            if (!class_exists('AiSensyAPI') && is_file(ROOT_PATH . '/whatsapp/aisensy.php')) {
                require_once ROOT_PATH . '/whatsapp/aisensy.php';
            }
            if (class_exists('AiSensyAPI') && AiSensyAPI::enabled()) {
                self::$lastProviderError = '';
                $label = (string) ($meta['label'] ?? ucfirst(str_replace('_', ' ', (string) ($meta['purpose'] ?? 'message'))));
                $r = AiSensyAPI::sendAny($number, $message, $mediaUrl, (string) ($meta['name'] ?? ''), $label);
                if ($r['success']) {
                    self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'aisensy', 'reason' => ''];
                    self::logMessage('whatsapp', $number, $message, 'sent', [
                        'provider' => 'aisensy', 'bookingId' => $bookingId, 'sid' => (string) $r['message_id'],
                    ] + $meta);
                    return true;
                }
                self::$lastProviderError = 'AiSensy: ' . (string) $r['error'];
            }
        }

        /* 30 Oct 2026 (owner: "AiSensy chaldaina bhane Meta ko official API
           bata pathaos"): the configured sender (AiSensy with no key, a
           refusal, Twilio / Gupshup down) could not send - the official Meta
           Cloud API on the bot number carries it: free inside the 24 h
           window, else the approved template, paced through the outbox
           (includes/wasend.php, admin/wa-outbox.php). Not for click_to_chat
           (no API on purpose) or cloud_api (already tried above). */
        $cf = self::cloudFallback($driver, $number, $message, $mediaUrl, $templateVars, $bookingId, $meta, $freeTried);
        if ($cf !== null) {
            return $cf;
        }

        // No driver configured, or the configured driver failed — log a
        // click-to-chat link so staff can still send the message with one tap
        // from the admin logs/tools.
        $link = whatsappLink($number, $message);
        $secretLink = ($meta['purpose'] ?? '') === 'team_credentials';
        try {
            require_once __DIR__ . '/wasend.php';
            $secretLink = $secretLink || WaSend::isSecret((string) ($meta['purpose'] ?? 'message'), $message);
        } catch (Throwable $ignored) {
        }
        Logger::info('WhatsApp click-to-chat queued', ['to' => $number,
            'link' => ($secretLink ? '[hidden: carries a one-time code / password]' : $link)], 'whatsapp');
        self::$journal[] = ['to' => $number, 'ok' => false, 'link' => $link, 'driver' => $driver, 'reason' => $paused ? 'paused' : 'fallback'];
        // The customer has NOT been reached — only staff got a tappable link.
        // Persisting it is what makes the miss recoverable: admin/messages-log
        // can list it, and cron/whatsapp-retry.php re-sends it once the sender
        // works again. Before this row existed the miss lived only in a file
        // log no screen reads, so a failed ticket was simply lost.
        self::logMessage('whatsapp', $number, $message, 'failed', [
            'provider' => $driver, 'bookingId' => $bookingId,
            'error'    => $paused
                ? 'sender paused after an account-level refusal - click-to-chat link only'
                : ($driver === 'click_to_chat'
                    ? 'no WhatsApp API configured - click-to-chat link only'
                    : (self::$lastProviderError !== ''
                        ? 'provider refused the send: ' . mb_substr(self::$lastProviderError, 0, 300) . ' - click-to-chat link only'
                        : 'provider refused the send - click-to-chat link only')),
        ] + $meta);
        return $link;
    }

    /**
     * The official Meta Cloud API as the fallback sender (30 Oct 2026,
     * includes/wasend.php). null = not attempted (the caller carries on to
     * its click-to-chat link exactly as before); true = Meta accepted it;
     * a wa.me link = it waits in the outbox (paced / no window and no
     * template; a "failed" click-to-chat row is written for it here) or Meta
     * refused it (WaSend already wrote that attempt's message_logs row).
     */
    private static function cloudFallback(string $driver, string $number, string $message, ?string $mediaUrl, array $templateVars, ?int $bookingId, array $meta, bool $freeTried): bool|string|null
    {
        if ($driver === 'cloud_api' || $driver === 'click_to_chat') {
            return null;
        }
        try {
            require_once __DIR__ . '/wasend.php';
            if (!WaSend::fallbackOn() || !WaSend::cloudConfigured()) {
                return null;
            }
            $r = WaSend::fallback($number, $message, $mediaUrl, (string) ($meta['purpose'] ?? 'message'), [
                'bookingId'     => $bookingId,
                'admin_id'      => (int) ($meta['admin_id'] ?? 0),
                'tpl_vars'      => $templateVars,
                'template_name' => (string) ($meta['template_name'] ?? ''),
                'template_lang' => (string) ($meta['template_lang'] ?? 'en'),
                'skip_free'     => $freeTried,
                'label'         => (string) ($meta['label'] ?? ''),
                'name'          => (string) ($meta['name'] ?? ''),
            ]);
        } catch (Throwable $e) {
            Logger::warning('Cloud API fallback failed: ' . $e->getMessage(), ['to' => $number], 'whatsapp');
            return null;
        }
        if ($r['state'] === 'skipped' || ($r['state'] === 'failed' && $r['id'] <= 0)) {
            return null;
        }
        if ($r['state'] === 'sent') {
            self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'cloud_api', 'reason' => 'cloud_fallback', 'ref' => $r['message_id']];
            return true;
        }
        if ($r['state'] === 'failed') {
            self::$lastProviderError = 'Cloud API: ' . $r['error'];
        }
        /* Queued (paced) or waiting (no window, template held / not set): the
           passenger is not reached yet. The same "failed" row the click-to-chat
           fallback below writes, so "Tickets to hand over", the fail alert and
           the messages log still see it, and cron/whatsapp-retry's tries and
           backoff advance. The outbox's own "sent" row clears it when it goes. */
        if ($r['state'] === 'queued' || $r['state'] === 'waiting') {
            $why = $r['error'] !== '' ? $r['error'] : $r['how'];
            self::logMessage('whatsapp', $number, $message, 'failed', [
                'provider'  => $driver, 'bookingId' => $bookingId,
                'error'     => mb_substr('Cloud API outbox #' . (int) $r['id'] . ' ' . $r['state'] . ': ' . $why . ' - click-to-chat link only', 0, 255),
            ] + $meta);
        }
        $link = whatsappLink($number, $message);
        self::$journal[] = ['to' => $number, 'ok' => false, 'link' => $link, 'driver' => 'cloud_api',
                            'reason' => $r['state'] === 'failed' ? 'cloud_failed' : ($r['state'] === 'unknown' ? 'cloud_unknown' : 'cloud_queued'),
                            'ref' => $r['message_id']];
        return $link;
    }

    /* -----------------------------------------------------------------
     *  Twilio sender breaker (7 Sep 2026)
     *
     *  Twilio answers an ACCOUNT-level refusal — 20003 (bad credentials,
     *  or "compliance profile is not approved": the Trust Hub KYC is still
     *  pending), 20005 (account inactive), 20006/20008 (not permitted) — the
     *  same way for every message, so retrying it on each ticket only adds
     *  a ~300 ms round trip to the sale and a red line to the log. One such
     *  answer pauses the sender for TWILIO_PAUSE_SEC; the pause lives in
     *  kv_store (shared by web and cron), lapses on its own, and the admin
     *  "Test WhatsApp" tool clears it the moment a test goes through.
     * --------------------------------------------------------------- */

    private const TWILIO_PAUSE_KEY = 'notify.twilio_wa.pause';
    private const TWILIO_PAUSE_SEC = 900;
    /** Twilio error codes that condemn the account, not this one message. */
    private const TWILIO_ACCOUNT_CODES = [20003, 20005, 20006, 20008];

    /** Request-scoped memo so a burst (cron reminders) reads kv_store once. */
    private static ?array $twilioPauseMemo = null;
    private static bool $twilioPauseRead = false;

    /**
     * The active pause, or null when Twilio may be tried.
     *
     * @return array{until: int, status: int, code: int, message: string, since: int}|null
     */
    public static function twilioPause(): ?array
    {
        if (!self::$twilioPauseRead) {
            self::$twilioPauseRead = true;
            self::$twilioPauseMemo = self::kvGet(self::TWILIO_PAUSE_KEY);
        }
        $p = self::$twilioPauseMemo;
        if ($p === null || (int) ($p['until'] ?? 0) <= time()) {
            return null;
        }

        return [
            'until'   => (int) $p['until'],
            'status'  => (int) ($p['status'] ?? 0),
            'code'    => (int) ($p['code'] ?? 0),
            'message' => (string) ($p['message'] ?? ''),
            'since'   => (int) ($p['since'] ?? 0),
        ];
    }

    /** Does this Twilio answer mean the ACCOUNT cannot send (vs. this one number)? */
    public static function twilioAccountBlocked(int $status, int $code): bool
    {
        return in_array($code, self::TWILIO_ACCOUNT_CODES, true) || ($code === 0 && $status === 401);
    }

    /** Pause the sender after an account-level refusal (see twilioPause()). */
    public static function twilioPauseSet(int $status, int $code, string $message): void
    {
        $now = time();
        $row = [
            'until'   => $now + self::TWILIO_PAUSE_SEC,
            'status'  => $status,
            'code'    => $code,
            // Both screens quote this inside a sentence of their own —
            // "…the account (<message>). Automatic sends are paused…" — so the
            // provider's own full stop is trimmed to avoid "approved.)."
            'message' => rtrim(mb_substr(trim($message), 0, 200), " \t.,;:"),
            'since'   => $now,
        ];
        self::kvSet(self::TWILIO_PAUSE_KEY, $row);
        self::$twilioPauseMemo = $row;
        self::$twilioPauseRead = true;
        Logger::warning('WhatsApp Twilio sender paused after an account-level refusal — click-to-chat fallback until ' . date('H:i', $row['until']) . ', then retried automatically', [
            'status' => $status, 'code' => $code, 'message' => $row['message'],
        ], 'whatsapp');
    }

    /** Lift the pause (a test send went through, or the office fixed the account). */
    public static function twilioResume(): void
    {
        self::kvDelete(self::TWILIO_PAUSE_KEY);
        self::$twilioPauseMemo = null;
        self::$twilioPauseRead = true;
    }

    /** @return array<string, mixed>|null */
    private static function kvGet(string $key): ?array
    {
        try {
            $raw = Database::scalar("SELECT kvalue FROM kv_store WHERE kscope = 'global' AND kkey = :k LIMIT 1", ['k' => $key]);
        } catch (Throwable $e) {
            return null;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $v = json_decode($raw, true);

        return is_array($v) ? $v : null;
    }

    /** @param array<string, mixed> $value */
    private static function kvSet(string $key, array $value): void
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        try {
            Database::run(
                "INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('global', :k, :v, 'notify')
                 ON DUPLICATE KEY UPDATE kvalue = :v2, updated_by = 'notify'",
                ['k' => $key, 'v' => $json, 'v2' => $json]
            );
        } catch (Throwable $e) {
            Logger::warning('Notify kv write failed', ['key' => $key, 'e' => $e->getMessage()], 'whatsapp');
        }
    }

    private static function kvDelete(string $key): void
    {
        try {
            Database::run("DELETE FROM kv_store WHERE kscope = 'global' AND kkey = :k", ['k' => $key]);
        } catch (Throwable $e) {
            Logger::warning('Notify kv delete failed', ['key' => $key, 'e' => $e->getMessage()], 'whatsapp');
        }
    }

    /**
     * Diagnostic test send for the admin "Send test WhatsApp" tool. Unlike
     * whatsapp() (which returns a plain bool), this surfaces the provider's
     * real status / error so an owner can confirm the Twilio setup in one
     * click. Never throws — returns ['ok'=>bool, 'stage'=>string, 'detail'=>string].
     */
    public static function whatsappTest(string $phone, ?string $countryHint = null): array
    {
        $driver = Settings::getString('whatsapp_driver', 'click_to_chat');
        $number = self::intlDigits($phone, $countryHint);
        if ($number === '') {
            return ['ok' => false, 'stage' => 'number',
                'detail' => 'Enter a valid mobile number with country code, e.g. +9198XXXXXXXX (India) or +97798XXXXXXXX (Nepal).'];
        }
        $msg = '✅ ' . Settings::getString('company_name', APP_NAME)
             . ' WhatsApp परीक्षण। यो सन्देश देखिएमा, तपाईंको स्वचालित टिकट अलर्ट चलिरहेको छ। 🎫';

        // av1: staging / test kill switch - the test is held, no provider is called.
        if (self::sendKilled()) {
            self::logMessage('whatsapp', $number, $msg, 'skipped', [
                'provider' => $driver, 'purpose' => 'test', 'error' => self::SEND_DISABLED_WHY,
            ]);
            return ['ok' => false, 'stage' => 'config', 'detail' => self::SEND_DISABLED_WHY . '.'];
        }

        if ($driver === 'twilio') {
            $sid   = Settings::getString('twilio_account_sid', '');
            $token = Settings::getString('twilio_auth_token', '');
            $from  = Settings::getString('twilio_whatsapp_from', '');
            if ($sid === '' || $token === '' || $from === '') {
                return ['ok' => false, 'stage' => 'config',
                    'detail' => 'Twilio is selected but SID / Auth Token / WhatsApp sender is missing. Fill all three above, Save, then test again.'];
            }
            $fromN = str_starts_with(trim($from), 'whatsapp:')
                ? trim($from) : 'whatsapp:+' . (preg_replace('/\D/', '', $from) ?? '');
            $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query(['From' => $fromN, 'To' => 'whatsapp:+' . $number, 'Body' => $msg]),
                CURLOPT_USERPWD        => $sid . ':' . $token,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
                CURLOPT_TIMEOUT        => 20,
            ]);
            $response = curl_exec($ch);
            $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);
            $json = json_decode((string) $response, true);
            if ($status >= 200 && $status < 300) {
                // The account sends again — lift any breaker pause at once so
                // the next ticket goes out automatically, not in 15 minutes.
                self::twilioResume();
                $sidOut = is_array($json) ? (string) ($json['sid'] ?? '') : '';
                return ['ok' => true, 'stage' => 'sent',
                    'detail' => 'Sent to +' . $number . ' — open WhatsApp on that phone to confirm.'
                        . ($sidOut !== '' ? ' (Twilio SID ' . $sidOut . ')' : '')];
            }
            $twMsg  = is_array($json) ? (string) ($json['message'] ?? '') : '';
            $twCode = is_array($json) ? (int) ($json['code'] ?? 0) : 0;
            Logger::error('WhatsApp test failed', ['status' => $status, 'code' => $twCode, 'resp' => $response], 'whatsapp');
            $pausedNote = '';
            if (self::twilioAccountBlocked($status, $twCode)) {
                self::twilioPauseSet($status, $twCode, $twMsg);
                $pausedNote = ' Automatic sends now use the click-to-chat fallback for ' . (int) (self::TWILIO_PAUSE_SEC / 60)
                            . ' minutes at a time and retry Twilio by themselves; a successful test here resumes them immediately.';
            }
            return ['ok' => false, 'stage' => 'api',
                'detail' => ($twMsg !== '' ? $twMsg : ('Twilio HTTP ' . $status))
                    . ($twCode ? ' (code ' . $twCode . ')' : '')
                    . self::twilioHint($twCode)
                    . ($curlErr !== '' ? ' · ' . $curlErr : '')
                    . $pausedNote];
        }

        if ($driver === 'aisensy') {
            $ok = self::whatsapp($phone, $msg, null, $countryHint, [], null, ['purpose' => 'test', 'label' => 'WhatsApp test']);
            $last = self::$journal !== [] ? self::$journal[count(self::$journal) - 1] : [];
            if ($ok === true && ($last['driver'] ?? '') === 'cloud_api') {
                return ['ok' => true, 'stage' => 'sent', 'detail' => 'AiSensy could not send, so the official Meta Cloud API number sent it to +' . $number . ' (' . (string) ($last['reason'] ?? '') . ') - check WhatsApp on that phone.'];
            }
            if ($ok !== true && ($last['reason'] ?? '') === 'cloud_queued') {
                return ['ok' => false, 'stage' => 'api', 'detail' => 'AiSensy could not send; the Meta Cloud API outbox holds it for +' . $number . ' (outside the 24 h window with no approved template, or paced) - see Admin -> WhatsApp outbox.'];
            }
            return $ok === true
                ? ['ok' => true, 'stage' => 'sent', 'detail' => 'AiSensy accepted it for +' . $number . ' - check WhatsApp on that phone (delivery shows in Admin -> Messages log).']
                : ['ok' => false, 'stage' => 'api', 'detail' => 'AiSensy did not accept it' . (self::$lastProviderError !== '' ? ': ' . self::$lastProviderError : '') . (($last['reason'] ?? '') === 'number' ? ' (not a usable number)' : '') . '.'];
        }

        if ($driver === 'cloud_api') {
            $ok = self::whatsapp($phone, $msg, null, $countryHint);
            return $ok === true
                ? ['ok' => true, 'stage' => 'sent', 'detail' => 'Sent to +' . $number . ' via Meta Cloud API — check WhatsApp on that phone.']
                : ['ok' => false, 'stage' => 'api', 'detail' => 'Meta Cloud API send failed — check whatsapp_api_token / whatsapp_phone_id and logs/ (channel: whatsapp).'];
        }

        if ($driver === 'gupshup') {
            require_once ROOT_PATH . '/whatsapp/gupshup.php';
            if (GUPSHUP_API_KEY === '' || GUPSHUP_SOURCE_NUMBER === '') {
                return ['ok' => false, 'stage' => 'config',
                    'detail' => 'Gupshup is selected but GUPSHUP_API_KEY / GUPSHUP_SOURCE_NUMBER are missing. Fill them in Settings (or the FPM env), Save, then test again.'];
            }
            $ok = self::whatsapp($phone, $msg, null, $countryHint);
            return $ok === true
                ? ['ok' => true, 'stage' => 'sent', 'detail' => 'Sent to +' . $number . ' via Gupshup — check WhatsApp on that phone.']
                : ['ok' => false, 'stage' => 'api',
                    'detail' => 'Gupshup send failed'
                        . (self::$lastProviderError !== '' ? ' — ' . mb_substr(self::$lastProviderError, 0, 300) : '')
                        . '. Check gupshup_api_key / gupshup_app_name / gupshup_source and logs/ (channel: whatsapp).'];
        }

        return ['ok' => false, 'stage' => 'driver',
            'detail' => 'WhatsApp driver is "click-to-chat", which does not auto-send. Set whatsapp_driver to "aisensy" (recommended), "twilio", "cloud_api" or "gupshup" above, Save, then test.'];
    }

    /** Friendly, actionable advice for the common Twilio WhatsApp error codes. */
    private static function twilioHint(int $code): string
    {
        return match ($code) {
            63015, 63016 => ' — Tip: the recipient must first message your sandbox number the join code (e.g. "join <word>") once. Production needs an approved WhatsApp sender.',
            63007        => ' — Tip: the WhatsApp sender (twilio_whatsapp_from) is not a valid WhatsApp Twilio number. For testing use the sandbox number whatsapp:+14155238886.',
            21211, 21214 => ' — Tip: the destination number looks invalid. Enter it in full international form (country code + number).',
            20003        => ' — Tip: Twilio refused the account. If the message says "compliance profile is not approved", finish the Trust Hub KYC in the Twilio Console; otherwise the Account SID or Auth Token is wrong — copy them again (SID starts with AC…).',
            21606, 21910 => ' — Tip: the sender number can\'t message this destination. Check the sender is WhatsApp-enabled.',
            default      => '',
        };
    }

    /**
     * Re-send just the confirmed-ticket WhatsApp (with the PDF) for one
     * booking — used by the admin "Resend WhatsApp ticket" button when the
     * first automatic send failed (e.g. the customer had not yet joined the
     * Twilio sandbox). Mirrors bookingConfirmed()'s WhatsApp block exactly.
     * Returns a structured result; never throws.
     */
    /**
     * The {{1}}..{{7}} map the approved WhatsApp ticket template expects.
     *
     * One source of truth on purpose: bookingConfirmed() built these inline,
     * so the manual "Resend WhatsApp ticket" button sent none and fell to the
     * free-form Body branch — which a template-only WABA sender rejects with
     * 63016. The only recovery button in the admin UI therefore could not
     * deliver a ticket at all.
     *
     * Every slot is non-empty: WhatsApp rejects a template with a blank
     * variable, and strtotime() is guarded because a malformed boarding time
     * returns false, which date() rejects under strict_types.
     */
    /** Devanagari digits, so a Nepali message never prints "2026". */
    private static function nepaliDigits(string $s): string
    {
        return strtr($s, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४',
                          '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
    }

    /** "शनिबार, १९ सेप्टेम्बर २०२६" — the travel date as a passenger reads it. */
    private static function nepaliDateLine(string $ymd): string
    {
        $ts = strtotime($ymd);
        if ($ts === false) {
            return $ymd;
        }
        $days = ['Sun' => 'आइतबार', 'Mon' => 'सोमबार', 'Tue' => 'मङ्गलबार', 'Wed' => 'बुधबार',
                 'Thu' => 'बिहिबार', 'Fri' => 'शुक्रबार', 'Sat' => 'शनिबार'];
        $months = [1 => 'जनवरी', 'फेब्रुअरी', 'मार्च', 'अप्रिल', 'मे', 'जुन',
                    'जुलाई', 'अगस्ट', 'सेप्टेम्बर', 'अक्टोबर', 'नोभेम्बर', 'डिसेम्बर'];

        return ($days[date('D', $ts)] ?? '') . ', '
             . self::nepaliDigits((string) date('j', $ts)) . ' '
             . ($months[(int) date('n', $ts)] ?? '') . ' '
             . self::nepaliDigits((string) date('Y', $ts));
    }

    private static function ticketTemplateVars(array $booking, bool $labelled = false): array
    {
        $facts   = self::ticketFacts($booking);
        $pnr     = (string) ($booking['pnr'] ?? '');
        $company = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)

        /* 19 Nov 2026 (WA-2): shg_ticket_v2 (the duplicate, includes/watplmeta.php)
           has the same 6 variables as shg_ticket_image. */
        $tplNow = Settings::getString('whatsapp_template_name', '');
        try {
            require_once __DIR__ . '/watplmeta.php';
            $tplNow = WaTplMeta::ticketTemplate()['name'] ?: $tplNow;
        } catch (Throwable $ignored) {
        }
        if (!$labelled && in_array($tplNow, ['shg_ticket_image', 'shg_ticket_v2'], true)) {
            $name = trim((string) Database::scalar(
                'SELECT full_name FROM booking_passengers WHERE booking_id = :id ORDER BY id LIMIT 1',
                ['id' => (int) ($booking['id'] ?? 0)], ''
            ));
            [$from, $to] = array_pad(explode(' → ', $facts['route'], 2), 2, '');
            return [
                '1' => $name ?: 'Passenger',
                '2' => $from ?: '-',
                '3' => $to ?: '-',
                '4' => $facts['date'] !== '' ? formatDate($facts['date'], 'j M Y') : '-',
                '5' => $facts['seats'] ?: '-',
                '6' => $pnr ?: '-',
                '7' => Ticket::imageUrl($pnr),
            ];
        }

        $board = $facts['boardingStop'] !== ''
            ? $facts['boardingStop']
            : ($facts['route'] !== '' ? explode(' → ', $facts['route'])[0] : '');

        /* The stored stop label carries machine bits a passenger must never
           read: a trailing "@ 21:00" and a "[23.171,72.623]" GPS pair. The
           message showed both, the time twice. Strip them; the time is
           printed once, formatted, below. */
        $board = (string) preg_replace('/\s*\[[^\]]*\]\s*/u', ' ', $board);
        $board = (string) preg_replace('/\s*@\s*[0-2]?\d:\d{2}\s*$/u', '', trim($board));
        $board = trim((string) preg_replace('/\s{2,}/u', ' ', $board));

        $time = '';
        foreach ([$facts['boardingTime'], $facts['depTime']] as $cand) {
            if ($cand === '') {
                continue;
            }
            $ts = strtotime($cand);
            if ($ts !== false) {
                $time = date('g:i A', $ts);
                break;
            }
        }
        $boardLine = trim($board . ($time !== '' ? ' · ' . $time : ''));

        /* The template in force decides the language of these values: a
           Nepali template must not print "2026-09-19". */
        $nepali = str_starts_with(Settings::getString('whatsapp_template_lang', 'en'), 'hi')
               || str_starts_with(Settings::getString('whatsapp_template_lang', 'en'), 'ne');

        $dateLine = $facts['date'] !== ''
            ? ($nepali ? self::nepaliDateLine($facts['date']) : formatDate($facts['date'], 'D, j M Y'))
            : '-';

        /* "UE5, UE6" alone leaves the passenger counting berths to know how
           many people the ticket covers. */
        $seatLine = $facts['seats'] !== '' ? $facts['seats'] : '-';
        $seatN    = $facts['seats'] !== ''
            ? count(array_filter(array_map('trim', explode(',', $facts['seats']))))
            : 0;
        if ($seatN > 1) {
            $seatLine .= $nepali
                ? ' · ' . self::nepaliDigits((string) $seatN) . ' जना'
                : ' · ' . $seatN . ' passengers';
        }

        return [
            '1' => $pnr                !== '' ? $pnr                : '-',
            '2' => $facts['route']     !== '' ? $facts['route']     : $company,
            '3' => $dateLine,
            '4' => $boardLine          !== '' ? $boardLine          : '-',
            '5' => $seatLine,
            // 25 Nov 2026 (wx1): an NPR sale reads रू NPR here too, like the free-form text + ticket image.
            '6' => self::waAmount($booking),
            // {{7}} is the template's IMAGE header — the ticket PNG itself.
            '7' => Ticket::imageUrl($pnr),
        ];
    }

    public static function resendTicketWhatsApp(array $booking): array
    {
        $company = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr     = (string) ($booking['pnr'] ?? '');
        if (self::usablePhone($booking['contact_phone'] ?? '') === '') {
            return ['ok' => false, 'detail' => 'This booking has no usable contact phone number on file.'];
        }
        // 5 Oct 2026: the approved AiSensy ticket template first — the Meta
        // number below has been refusing everything (131042) while the desk
        // was told "re-sent". Falls through to the old path if AiSensy is off
        // or refuses.
        try {
            if (!class_exists('AiSensyAPI') && is_file(ROOT_PATH . '/whatsapp/aisensy.php')) {
                require_once ROOT_PATH . '/whatsapp/aisensy.php';
            }
            if (class_exists('AiSensyAPI')) {
                $ais = AiSensyAPI::resendTicket($booking);
                if ($ais['ok']) {
                    return ['ok' => true, 'provider' => 'aisensy',
                        'detail' => 'Ticket re-sent to +' . $ais['to'] . ' on WhatsApp (ticket photo, approved template).'];
                }
                // AiSensy is the sender (mode always) and it really tried this
                // number: the Meta path below only adds a second failed row.
                if ($ais['to'] !== '' && (AiSensyAPI::mode() === 'always' || Settings::getString('whatsapp_driver', '') === 'aisensy')) {
                    return ['ok' => false, 'provider' => 'aisensy',
                        'detail' => 'AiSensy did not accept the ticket for +' . $ais['to'] . ': ' . ($ais['detail'] !== '' ? $ais['detail'] : 'no reason given') . '.'];
                }
            }
        } catch (Throwable $e) {
            Logger::warning('AiSensy resend failed', ['pnr' => $pnr, 'err' => $e->getMessage()], 'whatsapp');
        }
        // PNG first (5 Sep 2026): the image opens right in WhatsApp — no PDF
        // viewer needed. The PDF stays one line below for printing.
        $ticketUrl = Ticket::imageUrl($pnr);      // carries the §25 download key
        $text = "🚌 " . $company . "\n"
              . "तपाईंको बुकिङ " . $pnr . " पक्का भयो ✅\n"
              . "जम्मा: " . self::waAmount($booking) . "\n"
              . "तपाईंको टिकट (फोटो): " . $ticketUrl . "\n"
              . "प्रिन्ट गर्ने (PDF): " . Ticket::downloadUrl($pnr) . "\n"
              . self::pickupMapLine($booking)
              . "📍 बस कहाँ छ (लाइभ): " . Ticket::trackUrl($pnr) . "\n"
              . "राम्रो यात्रा होस्! 🙏";
        $mediaUrl = Settings::getBool('whatsapp_send_pdf', true) ? $ticketUrl : null;
        // Same template variables bookingConfirmed() sends: without them this
        // falls to the free-form Body branch, which a template-only WhatsApp
        // sender rejects with 63016 — i.e. the recovery button would fail
        // exactly when it is most needed.
        $res = self::whatsapp(
            (string) $booking['contact_phone'],
            $text,
            $mediaUrl,
            self::countryHint($booking),
            self::ticketTemplateVars($booking),
            isset($booking['id']) && (int) $booking['id'] > 0 ? (int) $booking['id'] : null,
            ['purpose' => 'ticket_resend']
        );
        if (self::lastSendSuppressed()) {
            return ['ok' => false, 'detail' => 'suppressed (idempotent) — the earlier ticket to this number is still recorded as sent, nothing new went out.'];
        }
        if ($res === true) {
            return ['ok' => true, 'detail' => 'Ticket re-sent to ' . $booking['contact_phone'] . ' on WhatsApp.'];
        }
        if (is_string($res) && $res !== '') {
            // Only the Twilio driver can be paused by the breaker; a pause row
            // left over from an earlier Twilio spell must not be offered as the
            // explanation for a Cloud API or click-to-chat outcome.
            $pause = Settings::getString('whatsapp_driver', 'click_to_chat') === 'twilio' ? self::twilioPause() : null;
            if ($pause !== null) {
                return ['ok' => false, 'link' => $res,
                    'detail' => 'Twilio is refusing the account right now (' . ($pause['message'] !== '' ? $pause['message'] : 'code ' . $pause['code'])
                        . '), so automatic sends are paused until ' . date('H:i', $pause['until'])
                        . ' and then retried by themselves. Send via the click-to-chat link for now, or fix the account and run "Test WhatsApp" in Settings to resume at once.'];
            }
            return ['ok' => false, 'link' => $res,
                'detail' => 'No WhatsApp API is configured, so nothing auto-sent. Set up Twilio in Settings (then use "Test WhatsApp"), or send via the click-to-chat link.'];
        }
        return ['ok' => false,
            'detail' => 'WhatsApp send failed. Use Settings → "Test WhatsApp" to see the exact Twilio error, or check logs/ (channel: whatsapp).'];
    }

    /** 19 Nov 2026: the {{3}} "Change:" line of shg_ticket_changed (one short English line per kind). */
    private const CHANGE_EN = [
        'reschedule' => 'travel date changed', 'missed_rebook' => 'rebooked after the missed bus', 'seat' => 'seat changed',
        'seat_cancelled' => 'a seat was cancelled', 'passenger' => 'passenger details updated', 'contact' => 'contact details updated',
        'payment' => 'payment details updated', 'paid' => 'payment details updated', 'agent' => 'ticket re-issued',
        'stops' => 'boarding or drop point updated', 'trip_change' => 'bus or time changed', 'reconfirm' => 'confirmed again',
    ];

    /**
     * Tell the passenger WHAT changed on their ticket (17 Sep 2026).
     *
     * Reschedule, missed-bus rebooking, seat change and detail edits all used
     * to re-send the plain "is CONFIRMED" ticket, so a passenger moved from
     * the 17th to the 18th was never told a date had moved — they found out at
     * the bus. This is the same delivery path as resendTicketWhatsApp() (same
     * PNG + PDF links, ticketTemplateVars, countryHint, message_logs row) with
     * a clear first line naming the change, in English plus a short Nepali
     * line like every other passenger message.
     *
     * Template-only senders: an approved WhatsApp template carries no free
     * text, so when one is in force (Twilio twilio_content_sid, or Cloud API
     * whatsapp_template_name) the send is EXACTLY resendTicketWhatsApp() — the
     * refreshed ticket goes out, the change note cannot — and the detail says
     * so. Never throws; best effort like the button it mirrors.
     *
     * @param array<string,mixed> $booking FULL BookingService::detail() array
     * @param string $what 'reschedule' | 'missed_rebook' | 'seat' | 'seat_cancelled' |
     *        'passenger' | 'contact' | 'payment' | 'agent' | 'paid' | 'stops' |
     *        'trip_change' | 'reconfirm' (the TicketSync kinds, 1 Oct 2026)
     * @param array<string,mixed> $ctx oldDate, newDate, seats (string|array),
     *        oldSeats, old, new, name, seat, refund — all optional, all display strings
     * @return array{ok: bool, detail: string, link?: string}
     */
    public static function ticketChanged(array $booking, string $what, array $ctx = []): array
    {
        if (!in_array($what, ['reschedule', 'missed_rebook', 'seat', 'seat_cancelled', 'passenger', 'contact',
                              'payment', 'agent', 'paid', 'stops', 'trip_change', 'reconfirm'], true)) {
            return ['ok' => false, 'detail' => 'Unknown ticket change kind "' . $what . '" — nothing sent.'];
        }
        $company = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr     = (string) ($booking['pnr'] ?? '');
        if (self::usablePhone($booking['contact_phone'] ?? '') === '') {
            return ['ok' => false, 'detail' => 'This booking has no usable contact phone number on file.'];
        }

        /* 19 Nov 2026 (WA-2): once shg_ticket_changed is APPROVED the change
           note itself rides on a template (new ticket picture as its header),
           so the shortcut below (plain resend) is not needed. */
        $changedTpl = null;
        try {
            require_once __DIR__ . '/watplmeta.php';
            if (WaTplMeta::ready('shg_ticket_changed')) {
                $facts0 = self::ticketFacts($booking);
                $pname  = trim((string) Database::scalar(
                    'SELECT full_name FROM booking_passengers WHERE booking_id = :id ORDER BY id LIMIT 1',
                    ['id' => (int) ($booking['id'] ?? 0)], ''
                ));
                $changedTpl = WaTplMeta::forPurpose('ticket_update', [
                    'name'   => $pname,
                    'pnr'    => $pnr,
                    'change' => ($what === 'trip_change' && is_scalar($ctx['busNew'] ?? null) && trim((string) $ctx['busNew']) !== '')
                        ? 'bus number changed: ' . (trim((string) (is_scalar($ctx['busOld'] ?? null) ? $ctx['busOld'] : '')) ?: '-') . ' -> ' . trim((string) $ctx['busNew']) . ', same seat'
                        : (self::CHANGE_EN[$what] ?? 'ticket updated'),
                    'date'   => $facts0['date'] !== '' ? formatDate($facts0['date'], 'j M Y') : '',
                    'seat'   => $facts0['seats'],
                    'header' => Ticket::imageUrl($pnr),
                ]);
            }
        } catch (Throwable $ignored) {
            $changedTpl = null;
        }

        $driver = Settings::getString('whatsapp_driver', 'click_to_chat');
        $templateInForce = $changedTpl === null && ($driver === 'aisensy'
            || ($driver === 'twilio' && Settings::getString('twilio_content_sid', '') !== '')
            || ($driver === 'cloud_api' && Settings::getString('whatsapp_template_name', '') !== '')
            || ($driver === 'gupshup' && (Settings::getString('whatsapp_template_name_gupshup', '') !== ''
                                           || Settings::getString('whatsapp_template_name', '') !== '')));
        if ($templateInForce) {
            $res = self::resendTicketWhatsApp($booking);
            $res['detail'] = (string) ($res['detail'] ?? '')
                . ' (Approved-template sender: the refreshed ticket was sent, the change note itself cannot ride on a template.)';
            return $res;
        }

        // Display strings for the change line; the caller passes what it knows.
        $fmt = static function (mixed $v): string {
            $s = trim((string) (is_scalar($v) ? $v : ''));
            return ($s !== '' && Security::isValidDate($s)) ? formatDate($s) : $s;
        };
        $seatStr = static function (mixed $v): string {
            return is_array($v) ? implode(', ', array_map('strval', $v)) : trim((string) (is_scalar($v) ? $v : ''));
        };
        $oldDate = $fmt($ctx['oldDate'] ?? '');
        $newDate = $fmt($ctx['newDate'] ?? '');
        $seats   = $seatStr($ctx['seats'] ?? ($ctx['new'] ?? ''));
        $old     = $seatStr($ctx['oldSeats'] ?? ($ctx['old'] ?? ''));
        $name    = trim((string) ($ctx['name'] ?? ''));
        $dates   = ($oldDate !== '' ? $oldDate . ' -> ' : '') . $newDate;
        $seatTail = $seats !== '' ? ' · seat(s) ' . $seats : '';

        switch ($what) {
            case 'reschedule':
                $en = 'Your ticket ' . $pnr . ' has been RESCHEDULED: ' . $dates . $seatTail;
                $np = 'तपाईंको टिकट ' . $pnr . ' को यात्रा मिति बदलियो: ' . $newDate . ($seats !== '' ? ' · सिट ' . $seats : '');
                break;
            case 'missed_rebook':
                $en = 'Your ticket ' . $pnr . ' has been REBOOKED after the missed bus: ' . $dates . $seatTail;
                $np = 'बस छुटेपछि तपाईंको टिकट ' . $pnr . ' नयाँ मितिमा सारियो: ' . $newDate . ($seats !== '' ? ' · सिट ' . $seats : '');
                break;
            case 'seat':
                $en = 'Your seat on ticket ' . $pnr . ' has CHANGED: ' . ($old !== '' ? $old . ' -> ' : '') . $seats;
                $np = 'टिकट ' . $pnr . ' को सिट बदलियो: ' . $seats;
                break;
            case 'contact':
                $en = 'Contact details on ticket ' . $pnr . ' have been UPDATED' . ($seats !== '' ? ': ' . $seats : '');
                $np = 'टिकट ' . $pnr . ' को सम्पर्क विवरण मिलाइयो।';
                break;
            case 'seat_cancelled':
                $cSeat   = $seatStr($ctx['seat'] ?? '');
                $cRefund = trim((string) ($ctx['refund'] ?? ''));
                $en = 'Seat ' . $cSeat . ' on ticket ' . $pnr . ' has been CANCELLED' . ($seats !== '' ? '; remaining seat(s) ' . $seats : '')
                    . ($cRefund !== '' ? '; refund ' . $cRefund : '');
                $np = 'टिकट ' . $pnr . ' को सिट ' . $cSeat . ' रद्द भयो।'
                    . ($seats !== '' ? ' बाँकी सिट: ' . $seats . '।' : '')
                    . ($cRefund !== '' ? ' फिर्ता: ' . $cRefund . '।' : '');
                break;
            case 'stops':
                $en = 'Boarding / drop point on ticket ' . $pnr . ' has been UPDATED' . ($seats !== '' ? ': ' . $seats : '');
                $np = 'टिकट ' . $pnr . ' को चढ्ने / ओर्लने ठाउँ मिलाइयो' . ($seats !== '' ? ': ' . $seats : '') . '।';
                break;
            case 'trip_change':
                /* 25 Nov 2026 (op5 bus swap, includes/busswap.php): the coach
                   under the trip was swapped - say the old and new number,
                   that the seat stays, the time and the PNR. */
                $busNew = trim((string) (is_scalar($ctx['busNew'] ?? null) ? $ctx['busNew'] : ''));
                if ($busNew !== '') {
                    $busOld = trim((string) (is_scalar($ctx['busOld'] ?? null) ? $ctx['busOld'] : '')) ?: '—';
                    $when   = trim((string) (is_scalar($ctx['time'] ?? null) ? $ctx['time'] : ''));
                    $en = 'Your bus number has changed: ' . $busOld . ' -> ' . $busNew . ', same seat' . ($seats !== '' ? ' (' . $seats . ')' : '')
                        . ($when !== '' ? ', time ' . $when : '') . ', PNR ' . $pnr;
                    $np = 'तपाईंको बस नम्बर परिवर्तन भयो: ' . $busOld . ' -> ' . $busNew . ', सिट उही' . ($seats !== '' ? ' (' . $seats . ')' : '')
                        . ($when !== '' ? ', समय ' . $when : '') . ', PNR ' . $pnr;
                    break;
                }
                $en = 'Your trip on ticket ' . $pnr . ' has CHANGED' . ($seats !== '' ? ': ' . $seats : '') . ($newDate !== '' ? ' · ' . $newDate : '');
                $np = 'टिकट ' . $pnr . ' को बस / समय बदलियो' . ($seats !== '' ? ': ' . $seats : '') . ($newDate !== '' ? ' · ' . $newDate : '') . '।';
                break;
            case 'reconfirm':
                $en = 'Your ticket ' . $pnr . ' is CONFIRMED again';
                $np = 'तपाईंको टिकट ' . $pnr . ' फेरि पक्का भयो।';
                break;
            case 'payment':
            case 'paid':
                $en = 'Payment details on ticket ' . $pnr . ' have been UPDATED';
                $np = 'टिकट ' . $pnr . ' को भुक्तानी विवरण मिलाइयो।';
                break;
            case 'agent':
                $en = 'Ticket ' . $pnr . ' has been re-issued';
                $np = 'टिकट ' . $pnr . ' फेरि जारी गरियो।';
                break;
            default: // passenger
                $en = 'Passenger details on ticket ' . $pnr . ' have been UPDATED' . ($name !== '' ? ' (' . $name . ')' : '');
                $np = 'टिकट ' . $pnr . ' को यात्रु विवरण मिलाइयो।';
                break;
        }

        $ticketUrl = Ticket::imageUrl($pnr);      // carries the §25 download key
        unset($en); // customer message is Nepali-only; $en kept for logs/readability above
        $text = "🚌 " . $company . "\n"
              . $np . "\n"
              . "जम्मा: " . self::waAmount($booking) . " (उही)\n"
              . "तपाईंको नयाँ टिकट (फोटो): " . $ticketUrl . "\n"
              . "प्रिन्ट गर्ने (PDF): " . Ticket::downloadUrl($pnr) . "\n"
              . self::pickupMapLine($booking)
              . "📍 बस कहाँ छ (लाइभ): " . Ticket::trackUrl($pnr) . "\n"
              . "नयाँ टिकट लिएर जानुहोला। राम्रो यात्रा होस्! 🙏";
        $mediaUrl = Settings::getBool('whatsapp_send_pdf', true) ? $ticketUrl : null;
        $res = self::whatsapp(
            (string) $booking['contact_phone'],
            $text,
            $mediaUrl,
            self::countryHint($booking),
            self::ticketTemplateVars($booking),
            isset($booking['id']) && (int) $booking['id'] > 0 ? (int) $booking['id'] : null,
            ['purpose' => 'ticket_update'] + ($changedTpl !== null ? ['meta_tpl' => $changedTpl] : [])
        );
        if (self::lastSendSuppressed()) {
            return ['ok' => false, 'detail' => 'suppressed (idempotent) — the change notice was not sent.'];
        }
        if ($res === true) {
            return ['ok' => true, 'detail' => 'Change notice (' . $what . ') sent to ' . $booking['contact_phone'] . ' on WhatsApp.'];
        }
        if (is_string($res) && $res !== '') {
            $pause = $driver === 'twilio' ? self::twilioPause() : null;
            if ($pause !== null) {
                return ['ok' => false, 'link' => $res,
                    'detail' => 'Twilio is refusing the account right now (' . ($pause['message'] !== '' ? $pause['message'] : 'code ' . $pause['code'])
                        . '), so automatic sends are paused until ' . date('H:i', $pause['until'])
                        . ' and then retried by themselves. Send via the click-to-chat link for now.'];
            }
            return ['ok' => false, 'link' => $res,
                'detail' => 'No WhatsApp API is configured, so nothing auto-sent. Send the change notice via the click-to-chat link.'];
        }
        return ['ok' => false,
            'detail' => 'WhatsApp send failed. Use Settings → "Test WhatsApp" to see the exact provider error, or check logs/ (channel: whatsapp).'];
    }

    /**
     * Send through Twilio's WhatsApp REST API (Basic auth: SID:AuthToken).
     * A non-empty $mediaUrl is delivered as a media message (PDF/image).
     *
     * $templateVars turns the send into an APPROVED-TEMPLATE send. WhatsApp
     * only allows free-form text within 24h of the customer's last message,
     * and a ticket confirmation is business-initiated (they booked on the
     * website, they never messaged us) — so a production sender MUST use a
     * template or Twilio answers 21654 "ContentSid Required".
     *
     * Configure `twilio_content_sid` with an approved template built to this
     * exact variable order (see bookingConfirmed()):
     *   {{1}} PNR   {{2}} route   {{3}} journey date
     *   {{4}} boarding point + time   {{5}} seats   {{6}} total fare
     *   {{7}} ticket PNG URL — the template's image header
     * The live template is "shg_ticket_confirmed" (twilio/media), whose media
     * is declared as ["{{7}}"], which is why the PNG goes in as a variable
     * rather than as MediaUrl.
     *
     * Leaving `twilio_content_sid` empty keeps the old free-form behaviour,
     * so this is inert until an approved template actually exists.
     */
    /**
     * Public URL Twilio POSTs delivery updates to, or '' when we cannot form
     * an https one (Twilio refuses a plain-http callback).
     *
     * Override with twilio_status_callback_url when the site sits behind a
     * proxy. It must be the EXACT public URL — api/twilio-status.php checks
     * the signature over it, and the www/non-www 301 breaks that check the
     * same way it does for the inbound webhook.
     */
    private static function statusCallbackUrl(): string
    {
        $override = trim(Settings::getString('twilio_status_callback_url', ''));
        if ($override !== '') {
            return $override;
        }
        $url = appUrl('api/twilio-status.php');
        return str_starts_with($url, 'https://') ? $url : '';
    }

    private static function whatsappTwilio(string $toDigits, string $message, ?string $mediaUrl, string $sid, string $token, string $from, array $templateVars = [], ?string &$providerRef = null, ?string $contentSidOverride = null): bool
    {
        if (self::sendKilled()) {   // av1: never reaches Twilio on staging / tests
            self::$lastProviderError = self::SEND_DISABLED_WHY;
            return false;
        }
        // Accept the "From" as "whatsapp:+1415...", "+1415..." or "1415...".
        $from = trim($from);
        if (!str_starts_with($from, 'whatsapp:')) {
            $from = 'whatsapp:+' . (preg_replace('/\D/', '', $from) ?? '');
        }

        $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';

        // 17 Sep 2026: a per-purpose approved template (agent statement,
        // payment reminder ...) may replace the global ticket template.
        $contentSid = ($contentSidOverride !== null && $contentSidOverride !== '')
            ? $contentSidOverride
            : Settings::getString('twilio_content_sid', '');

        if ($contentSid !== '' && $templateVars !== []) {
            // No MediaUrl here on purpose. In a Content template the image is
            // part of the template body ("media": ["{{7}}"]), so the ticket PNG
            // travels as template variable 7 — see bookingConfirmed(). Passing
            // MediaUrl alongside ContentSid does not fill that header.
            $fields = [
                'From'             => $from,
                'To'               => 'whatsapp:+' . $toDigits,
                'ContentSid'       => $contentSid,
                'ContentVariables' => (string) json_encode($templateVars, JSON_UNESCAPED_UNICODE),
            ];
        } else {
            $fields = [
                'From' => $from,
                'To'   => 'whatsapp:+' . $toDigits,
                'Body' => $message,
            ];
            if ($mediaUrl !== null && $mediaUrl !== '') {
                $fields['MediaUrl'] = $mediaUrl;
            }
        }

        // A 2xx here only means Twilio ACCEPTED the message. WhatsApp decides
        // later, and a rejection (63016 no approved template, 63112 Meta
        // disabled the WABA) arrives asynchronously on this callback. Without
        // it every accepted-then-failed ticket is recorded as "sent" and the
        // retry job never sees it — which is exactly what happened here: 19 of
        // the last 50 messages failed 63112 while the code counted them good.
        $cb = self::statusCallbackUrl();
        if ($cb !== '') {
            $fields['StatusCallback'] = $cb;
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($fields),
            CURLOPT_USERPWD        => $sid . ':' . $token,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT        => 20,
        ]);

        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        $json = json_decode((string) $response, true);

        if ($status >= 200 && $status < 300) {
            $providerRef = is_array($json) ? (string) ($json['sid'] ?? '') : '';

            // Twilio can reject inside the very same response — the create
            // returns 201 with status already "failed". Treating that as a
            // send is how a dead ticket got a green tick.
            $immediate = is_array($json) ? (string) ($json['status'] ?? '') : '';
            if ($immediate === 'failed' || $immediate === 'undelivered') {
                Logger::error('WhatsApp rejected on create', [
                    'status' => $immediate,
                    'code'   => is_array($json) ? ($json['error_code'] ?? null) : null,
                    'sid'    => $providerRef,
                ], 'whatsapp');
                return false;
            }
            return true;
        }

        Logger::error('WhatsApp Twilio API failed', ['status' => $status, 'resp' => $response, 'curl' => $curlErr], 'whatsapp');
        $code = is_array($json) ? (int) ($json['code'] ?? 0) : 0;
        if (self::twilioAccountBlocked($status, $code)) {
            self::twilioPauseSet($status, $code, is_array($json) ? (string) ($json['message'] ?? '') : '');
        }
        return false;
    }

    /**
     * Send through Meta's WhatsApp Cloud API (Bearer token on the Graph API).
     *
     * $templateVars works exactly as in whatsappTwilio(): when the template
     * name is configured the send becomes an approved-template send, which is
     * what WhatsApp requires for a business-initiated message like a ticket
     * confirmation. Body variables are {{1}}..{{6}} in key order; the ticket
     * PNG becomes the template's IMAGE header (carried as var 7 by
     * bookingConfirmed(), or as $mediaUrl).
     */
    private static function whatsappCloudApi(string $number, string $message, string $token, string $phoneId, ?string $mediaUrl = null, array $templateVars = [], string $mediaType = '', ?string &$providerRef = null, string $templateName = '', string $templateLang = 'en', bool $skipTemplate = false): bool
    {
        if (self::sendKilled()) {   // av1: never reaches Meta on staging / tests
            self::$lastProviderError = self::SEND_DISABLED_WHY;
            return false;
        }
        // 18 Sep 2026: the HTTP call (Graph API version, retry-once, per-day
        // log, message id) lives in whatsapp/api.php — one path for every
        // Meta send. This method only chooses the payload.
        require_once ROOT_PATH . '/whatsapp/api.php';

        // The ticket image: explicit media wins, else template var 7.
        $image = ($mediaUrl !== null && $mediaUrl !== '') ? $mediaUrl : (string) ($templateVars['7'] ?? '');
        /* A caller that names its own template (booking received, payment
           rejected, ...) wins over the ticket template in Settings.
           19 Nov 2026 (WA-2): the ticket template is the registry's first
           READY of [whatsapp_template_name, shg_ticket_v2]. */
        $template = $templateName;
        $lang     = $templateLang;
        if ($templateName === '') {
            $template = Settings::getString('whatsapp_template_name', '');
            $lang     = Settings::getString('whatsapp_template_lang', 'en');
            try {
                require_once __DIR__ . '/watplmeta.php';
                $tt       = WaTplMeta::ticketTemplate();
                $template = $tt['name'];
                $lang     = $tt['lang'];
            } catch (Throwable $ignored) {
            }
        }
        /* 19 Nov 2026 (WA-1): WaRoute::metaTemplate() already sent this
           message's template and Meta refused it - never send it a second
           time; the free picture / text below is the only other try. */
        if ($skipTemplate) {
            $template = '';
        }
        /* 25 Nov 2026 (mp4, includes/wahealth.php): while Meta billing is missing (131042) no
           template is sent - it would fail at delivery; and a number that just answered 131070
           (another app owns the chat) gets no free message. The caller's SMS / e-mail / wa.me
           link carries the ticket and the log says why. */
        try {
            require_once __DIR__ . '/wahealth.php';
            require_once __DIR__ . '/waroute.php';
            if ($template !== '' && $templateVars !== []) {
                $hold = WaHealth::billingHold();
                if ($hold !== '') {
                    $template = '';
                    if (!WaRoute::metaWindowOpen($number)) {
                        self::$lastProviderError = $hold;
                        return false;
                    }
                }
            }
            /* 1 Dec 2026 (Nepal saver): a Nepal customer's reminder / trip / offer template is not paid for -
               it goes as free text inside the 24 h window, else not at all (the ticket always goes). */
            if ($template !== '' && $templateVars !== []) {
                $np = WaRoute::nepalRefusal($number, $template);
                if ($np !== '') {
                    $template = '';
                    if (!WaRoute::metaWindowOpen($number)) {
                        self::$lastProviderError = $np;
                        return false;
                    }
                }
            }
            /* 1 Dec 2026 (wad1): a free message outside the 24 h window is refused by Meta every
               time (131070) - it is not sent; the hold also ends the moment the person writes. */
            if ($template === '' || $templateVars === []) {
                $freeHold = WaHealth::freeHold($number);
                if ($freeHold !== '') {
                    self::$lastProviderError = $freeHold;
                    return false;
                }
            }
        } catch (Throwable $ignored) {
        }

        if ($template !== '' && $templateVars !== []) {
            $bodyVars = $templateVars;
            unset($bodyVars['7']);          // 7 is the header image, not a body slot
            ksort($bodyVars, SORT_NATURAL);

            $components = [];
            $hdrImage = (string) ($templateVars['7'] ?? '');
            if ($hdrImage === '' && $templateName === '') {
                $hdrImage = $image;   // ticket path: media is the header
            }
            if ($hdrImage !== '') {
                $components[] = ['type' => 'header', 'parameters' => [
                    ['type' => 'image', 'image' => ['link' => $hdrImage]],
                ]];
            }
            $params = [];
            foreach ($bodyVars as $v) {
                $params[] = ['type' => 'text', 'text' => (string) $v];
            }
            if ($params !== []) {
                $components[] = ['type' => 'body', 'parameters' => $params];
            }

            $body = [
                'messaging_product' => 'whatsapp',
                'to'                => $number,
                'type'              => 'template',
                'template'          => [
                    'name'       => $template,
                    'language'   => ['code' => $lang],
                    'components' => $components,
                ],
            ];
        } elseif ($image !== '' && ($mediaType === 'document' || preg_match('/\.pdf(\?|$)/i', $image) === 1)) {
            // 17 Sep 2026: an agent statement is a PDF — WhatsApp wants that
            // as a 'document' (the image payload below would be rejected).
            $fn = basename((string) parse_url($image, PHP_URL_PATH));
            if (preg_match('/\.pdf$/i', $fn) !== 1) {
                $fn = 'statement.pdf';
            }
            $body = [
                'messaging_product' => 'whatsapp',
                'to'                => $number,
                'type'              => 'document',
                'document'          => ['link' => $image, 'caption' => mb_substr($message, 0, 1024), 'filename' => $fn],
            ];
        } elseif ($image !== '') {
            // The ticket is a PNG, so send it as an IMAGE — it then renders
            // inline in the chat. This used to go as a "document" named
            // ticket.pdf, which delivered a PNG under a .pdf filename that no
            // viewer could open properly.
            $body = [
                'messaging_product' => 'whatsapp',
                'to'                => $number,
                'type'              => 'image',
                // WhatsApp caps an image caption at 1024 characters.
                'image'             => ['link' => $image, 'caption' => mb_substr($message, 0, 1024)],
            ];
        } else {
            $body = [
                'messaging_product' => 'whatsapp',
                'to'                => $number,
                'type'              => 'text',
                'text'              => ['body' => $message],
            ];
        }

        // messaging_product / to are added by waGraphPost().
        $wasTemplate = ($body['type'] ?? '') === 'template';
        unset($body['messaging_product'], $body['to']);
        $r = waGraphPost($number, $body, (string) ($body['type'] ?? 'text'), $token, $phoneId);

        /* Meta refuses the template itself — not found, still in review,
           paused, or its shape changed. The message is fine, so send it as
           free text/image: inside a 24 h window it still reaches the
           customer, and the moment Meta approves the template this retry
           stops happening on its own. */
        if (!$r['success'] && $wasTemplate) {
            try {
                require_once __DIR__ . '/watplmeta.php';
                WaTplMeta::noteRefused((string) $template, (int) ($r['code'] ?? 0));
            } catch (Throwable $ignored) {
            }
        }
        /* 1 Dec 2026 (wad1): only while the 24 h window is open - outside it the free copy was a
           second refusal (131070) that hid the template's own error and held the number for 12 h. */
        $freeAfterTpl = true;
        try {
            $freeAfterTpl = WaHealth::freeHold($number) === '';
        } catch (Throwable $ignored) {
        }
        if (!$r['success'] && $wasTemplate && $freeAfterTpl
            && in_array((int) ($r['code'] ?? 0), [132000, 132001, 132005, 132007, 132012, 132015, 132016, 132068, 132069], true)) {
            $alt = $image !== ''
                ? ['type' => 'image', 'image' => ['link' => $image, 'caption' => mb_substr($message, 0, 1024)]]
                : ['type' => 'text', 'text' => ['body' => $message]];
            $r = waGraphPost($number, $alt, (string) $alt['type'], $token, $phoneId);
        }

        $providerRef = $r['message_id'];
        if (!$r['success']) {
            self::$lastProviderError = trim((string) ($r['error'] ?? ''));
        }

        return $r['success'];
    }

    /**
     * Gupshup driver (21 Sep 2026) — mirror image of whatsappCloudApi().
     * Same contract: pick the payload shape (template / image / document /
     * plain text) from what the caller passed and hand it to gupshupPost().
     * A refused template (Gupshup 1004/1005/…"template not approved") falls
     * back to a free-form image + caption or text, so a ticket inside a 24 h
     * service window still reaches the customer while a new template moves
     * through review.
     *
     * Templates: Gupshup identifies a template by NAME by default; when the
     * WABA is embedded-signup-linked to Gupshup the Meta-approved templates
     * are already synced and the SAME name works on both drivers, which is
     * why $templateName defaults to Settings::whatsapp_template_name.
     * $whatsapp_template_name_gupshup can override it when the templates
     * are cloned rather than synced.
     */
    private static function whatsappGupshup(string $number, string $message, ?string $mediaUrl = null, array $templateVars = [], string $mediaType = '', ?string &$providerRef = null, string $templateName = ''): bool
    {
        if (self::sendKilled()) {   // av1: never reaches Gupshup on staging / tests
            self::$lastProviderError = self::SEND_DISABLED_WHY;
            return false;
        }
        require_once ROOT_PATH . '/whatsapp/gupshup.php';

        // Header image: explicit media wins, else template var 7 (same
        // contract as ticketTemplateVars() -> Meta Cloud API).
        $image = ($mediaUrl !== null && $mediaUrl !== '') ? $mediaUrl : (string) ($templateVars['7'] ?? '');
        // Prefer the Gupshup-specific override when set; else the shared
        // whatsapp_template_name; a caller-supplied $templateName wins over
        // both.
        $template = $templateName !== ''
            ? $templateName
            : (Settings::getString('whatsapp_template_name_gupshup', '') !== ''
                ? Settings::getString('whatsapp_template_name_gupshup', '')
                : Settings::getString('whatsapp_template_name', ''));

        $r = ['success' => false, 'message_id' => '', 'error' => '', 'http' => 0, 'code' => 0];

        if ($template !== '' && $templateVars !== []) {
            $bodyVars = $templateVars;
            unset($bodyVars['7']);   // 7 is the header image, not a body slot
            ksort($bodyVars, SORT_NATURAL);
            $r = sendGupshupTemplate($number, $template, $bodyVars, $image !== '' ? $image : null);

            /* Gupshup refuses the template itself (typical codes 1002/1004/
               1005/2010 for "template not approved / paused / mismatched
               params"). The message is fine, so send it as free text / image
               inside an open 24 h window — the moment Gupshup approves the
               template this retry stops happening on its own. */
            if (!$r['success']) {
                $err = (string) ($r['error'] ?? '');
                $tplBad = str_contains($err, 'template') || str_contains($err, 'Template')
                    || in_array((int) $r['code'], [1002, 1004, 1005, 2010, 62, 66], true);
                if ($tplBad) {
                    if ($image !== '' && ($mediaType === 'document' || preg_match('/\.pdf(\?|$)/i', $image) === 1)) {
                        $fn = basename((string) parse_url($image, PHP_URL_PATH));
                        if (preg_match('/\.pdf$/i', $fn) !== 1) { $fn = 'statement.pdf'; }
                        $r = sendGupshupDocument($number, $image, $fn, mb_substr($message, 0, 1024));
                    } elseif ($image !== '') {
                        $r = sendGupshupImage($number, $image, mb_substr($message, 0, 1024));
                    } else {
                        $r = sendGupshupText($number, $message);
                    }
                }
            }
        } elseif ($image !== '' && ($mediaType === 'document' || preg_match('/\.pdf(\?|$)/i', $image) === 1)) {
            $fn = basename((string) parse_url($image, PHP_URL_PATH));
            if (preg_match('/\.pdf$/i', $fn) !== 1) { $fn = 'statement.pdf'; }
            $r = sendGupshupDocument($number, $image, $fn, mb_substr($message, 0, 1024));
        } elseif ($image !== '') {
            // Ticket path: the PNG rides inline in the chat with the caption.
            $r = sendGupshupImage($number, $image, mb_substr($message, 0, 1024));
        } else {
            $r = sendGupshupText($number, $message);
        }

        $providerRef = $r['message_id'];
        if (!$r['success']) {
            self::$lastProviderError = trim((string) ($r['error'] ?? ''));
        }
        return (bool) $r['success'];
    }

    /**
     * Normalise any phone number to international digits (country code +
     * subscriber number, no "+"). Numbers that already carry a country code
     * (11+ digits, or a 00 prefix) are kept as-is. A bare 10-digit local
     * number is resolved with the country hint when given ('NP' -> 977,
     * 'IN' -> 91), otherwise the configured default country code (91).
     *
     * India <-> Nepal both use 10-digit mobiles, so a bare 10-digit number is
     * genuinely ambiguous — the hint (derived from the booking's ID type)
     * keeps a Nepali customer's ticket from being sent to an Indian number.
     */
    private static function intlDigits(string $phone, ?string $countryHint = null): string
    {
        $d = preg_replace('/\D/', '', $phone) ?? '';
        if ($d === '') {
            return '';
        }
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 10) {
            // 19 Nov 2026 (i1): a stored dial code ('977' / '+977' / '91') is a hint too.
            $h = ltrim(strtoupper(trim((string) $countryHint)), '+');
            $countryHint = match ($h) { '977', 'NP' => 'NP', '91', 'IN' => 'IN', default => $countryHint };
            if ($countryHint === 'NP') {
                $cc = '977';
            } elseif ($countryHint === 'IN') {
                $cc = '91';
            } else {
                $cc = preg_replace('/\D/', '', Settings::getString('whatsapp_default_country', '91')) ?: '91';
            }
            $d = $cc . $d;
        }
        return $d;
    }

    /**
     * Best-effort country hint ('NP', 'IN', or null) for a booking, tried in
     * order of trust. India and Nepal share 10-digit mobiles, so a bare number
     * cannot be placed by its digits — without a hint intlDigits() prepends the
     * default (91), which is what sent Nepali tickets to strangers in India.
     *
     *   1. contact_country_code stamped ON the booking at sale time — the
     *      country the buyer picked for THIS ticket, so it is authoritative.
     *   2. a Nepali citizenship card as the ID document — a Nepal signal that
     *      also covers bookings made before the column existed.
     *   3. the country on the customer's account (users.country_code), chosen
     *      when they signed in — the retroactive fix for existing bookings.
     *
     * Anything unresolved returns null so the configured default still applies.
     */
    private static function countryHint(array $booking): ?string
    {
        $stamped = preg_replace('/\D/', '', (string) ($booking['contact_country_code'] ?? '')) ?? '';
        if ($stamped === '977') {
            return 'NP';
        }
        if ($stamped === '91') {
            return 'IN';
        }

        $idType = strtolower((string) ($booking['id_type'] ?? ''));
        if ($idType !== '' && str_contains($idType, 'nepal')) {
            return 'NP';
        }

        return self::countryFromAccount((string) ($booking['contact_phone'] ?? ''));
    }

    /**
     * The country the owner of this number chose when signing in
     * (users.country_code), as 'NP' / 'IN', or null when there is no account or
     * the lookup fails. Best-effort only: a notifier must never throw, so a DB
     * hiccup here simply defers to the configured default.
     */
    private static function countryFromAccount(string $phone): ?string
    {
        $norm = normalisePhone($phone);
        if ($norm === '' || preg_match('/^0+$/', $norm) === 1) {
            return null;
        }
        try {
            $cc = Database::scalar(
                'SELECT country_code FROM users WHERE phone = :p LIMIT 1',
                ['p' => $norm]
            );
        } catch (Throwable $e) {
            return null;
        }
        $cc = preg_replace('/\D/', '', (string) $cc) ?? '';
        if ($cc === '977') {
            return 'NP';
        }
        if ($cc === '91') {
            return 'IN';
        }
        return null;
    }

    /**
     * The country ('NP' / 'IN' / null) for a login code to a BARE 10-digit
     * number (19 Nov 2026, i1): the staff profile that owns it
     * (admin_profiles.country_code), else the one spelling (+977 / +91) that
     * has written to our Meta number, else the customer account
     * (users.country_code - last, because that column defaults to '91').
     * Two staff profiles that disagree = null (the configured default, as
     * before). Never throws.
     */
    public static function otpCountry(string $phone): ?string
    {
        $d = preg_replace('/\D/', '', $phone) ?? '';
        if (strlen($d) === 11 && str_starts_with($d, '0')) {
            $d = substr($d, 1);
        }
        if (strlen($d) !== 10 || preg_match('/^0+$/', $d) === 1) {
            return null;
        }
        $norm = static function (string $cc): ?string {
            $c = ltrim(strtoupper(trim($cc)), '+');
            return match ($c) { '977', 'NP' => 'NP', '91', 'IN' => 'IN', default => null };
        };
        try {
            $rows = Database::fetchAll(
                "SELECT DISTINCT p.country_code FROM admins a JOIN admin_profiles p ON p.admin_id = a.id
                  WHERE p.country_code IS NOT NULL AND p.country_code <> ''
                    AND (a.phone LIKE :a OR p.whatsapp LIKE :b OR p.display_phone LIKE :c)",
                ['a' => '%' . $d, 'b' => '%' . $d, 'c' => '%' . $d]
            );
            $seen = array_values(array_unique(array_filter(array_map(static fn(array $r): ?string => $norm((string) $r['country_code']), $rows))));
            if (count($seen) === 1) {
                return $seen[0];
            }
            if (count($seen) > 1) {
                return null;
            }
        } catch (Throwable $e) {
            // no profile table / column: the next record decides
        }
        /* The spelling that actually wrote to us comes BEFORE the customer
           account: users.country_code is NOT NULL DEFAULT '91', so a Nepal
           account that kept the default would otherwise send a +977 person's
           code to +91 (review, 19 Nov). */
        try {
            $np = (int) Database::scalar("SELECT kvalue FROM kv_store WHERE kscope = 'wa_inbound' AND kkey = :k", ['k' => '977' . $d], 0);
            $in = (int) Database::scalar("SELECT kvalue FROM kv_store WHERE kscope = 'wa_inbound' AND kkey = :k", ['k' => '91' . $d], 0);
            if ($np > 0 && $in <= 0) {
                return 'NP';
            }
            if ($in > 0 && $np <= 0) {
                return 'IN';
            }
        } catch (Throwable $e) {
        }
        return self::countryFromAccount($d);
    }


    /* =================================================================
     *  SMS channel (Twilio SMS REST API)
     *
     *  Reuses the same twilio_account_sid / twilio_auth_token as WhatsApp —
     *  only the sender differs (twilio_sms_from must be an SMS-capable
     *  number, not the WhatsApp sender). Every send is written to
     *  message_logs (the "Store SMS logs" requirement).
     * ================================================================= */

    /**
     * Send an SMS. Returns true only when the provider accepted it. A no-op
     * (returns false) when the SMS channel is off or the number is unusable.
     */
    public static function sms(string $phone, string $message, ?string $countryHint = null, ?int $bookingId = null): bool
    {
        if (!Settings::getBool('sms_enabled', false)) {
            return false;
        }

        $number = self::intlDigits($phone, $countryHint);
        if ($number === '') {
            return false;
        }

        // av1: staging / test kill switch - held as one 'skipped' row, no SMS provider is called.
        if (self::sendKilled()) {
            self::logMessage('sms', $number, $message, 'skipped', [
                'provider' => 'none', 'error' => self::SEND_DISABLED_WHY, 'bookingId' => $bookingId,
            ]);
            return false;
        }

        // One character outside GSM 03.38 (₹, →, ·, ⇄, en-dash) flips the whole
        // SMS to UCS-2 — 70 chars/segment instead of 160, so a one-part message
        // silently becomes three and costs 3×. Fold those few symbols to ASCII
        // here so every current and future SMS caller is covered in one place.
        $message = strtr($message, [
            '₹' => 'Rs ', '→' => ' - ', '⇄' => ' - ', '·' => ' ',
            '–' => '-', '—' => '-', '“' => '"', '”' => '"', '’' => "'",
        ]);

        $res = self::smsSend($number, $message);
        self::logMessage('sms', $number, $message, $res['ok'] ? 'sent' : 'failed', [
            'provider'  => $res['provider'] ?? 'twilio',
            'sid'       => $res['sid'],
            'error'     => $res['ok'] ? null : $res['error'],
            'bookingId' => $bookingId,
        ]);

        return $res['ok'];
    }

    /**
     * Diagnostic test send for the admin "Send test SMS" tool. Surfaces the
     * provider's real status / error. Never throws.
     *
     * @return array{ok: bool, stage: string, detail: string}
     */
    public static function smsTest(string $phone, ?string $countryHint = null): array
    {
        if (!Settings::getBool('sms_enabled', false)) {
            return ['ok' => false, 'stage' => 'driver',
                'detail' => 'The SMS channel is OFF. Tick sms_enabled above, Save, then test.'];
        }

        $number = self::intlDigits($phone, $countryHint);
        if ($number === '') {
            return ['ok' => false, 'stage' => 'number',
                'detail' => 'Enter a valid mobile number with country code, e.g. +9198XXXXXXXX (India) or +97798XXXXXXXX (Nepal).'];
        }

        $msg = '✅ ' . Settings::getString('company_name', APP_NAME)
             . ' SMS test. If you can read this, your automatic ticket SMS is working.';

        // av1: staging / test kill switch.
        if (self::sendKilled()) {
            self::logMessage('sms', $number, $msg, 'skipped', ['provider' => 'none', 'error' => self::SEND_DISABLED_WHY]);
            return ['ok' => false, 'stage' => 'config', 'detail' => self::SEND_DISABLED_WHY . '.'];
        }

        self::$smsForce = true;
        try {
            $res = self::smsSend($number, $msg);
        } finally {
            self::$smsForce = false;
        }
        self::logMessage('sms', $number, $msg, $res['ok'] ? 'sent' : 'failed', [
            'provider' => $res['provider'] ?? 'twilio', 'sid' => $res['sid'], 'error' => $res['ok'] ? null : $res['error'],
        ]);

        if ($res['ok']) {
            return ['ok' => true, 'stage' => 'sent',
                'detail' => 'Sent to +' . $number . ($res['sid'] !== '' ? ' (' . ucfirst((string) ($res['provider'] ?? 'twilio')) . ' ref ' . $res['sid'] . ')' : '') . ' — check that phone.'];
        }

        return ['ok' => false, 'stage' => 'api',
            'detail' => $res['error'] . ($res['code'] ? ' (code ' . $res['code'] . ')' : '') . self::twilioHint($res['code'])];
    }

    /**
     * Low-level Twilio SMS POST. Reads sid/token/from from settings; returns
     * a structured result so both sms() and smsTest() can share it.
     *
     * @return array{ok: bool, status: int, sid: string, code: int, error: string}
     */
    /**
     * Brevo transactional SMS (4 Oct 2026, owner: "mobile number ma link
     * janu paryo"). POST /v3/transactionalSMS/sms. Used when a Brevo API key
     * is set and sms_driver is not 'twilio' (the Twilio account is inactive).
     * Sender = setting sms_sender (alphanumeric, max 11, default SHGLOBAL).
     * Needs SMS credits in the Brevo account; India additionally needs a
     * DLT-registered sender + template, or the carrier drops the SMS.
     *
     * @return array{ok: bool, status: int, sid: string, code: int, error: string, provider: string}
     */
    private static function brevoSms(string $key, string $toDigits, string $message): array
    {
        if (self::sendKilled()) {   // av1
            return ['ok' => false, 'status' => 0, 'sid' => '', 'code' => 0, 'provider' => 'brevo', 'error' => self::SEND_DISABLED_WHY];
        }
        $sender = preg_replace('/[^A-Za-z0-9]/', '', Settings::getString('sms_sender', 'SHGLOBAL')) ?: 'SHGLOBAL';
        $ch = curl_init('https://api.brevo.com/v3/transactionalSMS/sms');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER     => ['api-key: ' . $key, 'accept: application/json', 'content-type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode([
                'sender'         => substr($sender, 0, 11),
                'recipient'      => $toDigits,
                'content'        => mb_substr($message, 0, 640),
                'type'           => 'transactional',
                'unicodeEnabled' => preg_match('/[^\x00-\x7F]/', $message) === 1,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $raw  = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = $raw === false ? curl_error($ch) : '';
        curl_close($ch);
        $j = json_decode(is_string($raw) ? $raw : '', true);
        $j = is_array($j) ? $j : [];
        if ($http >= 200 && $http < 300) {
            return ['ok' => true, 'status' => $http, 'sid' => (string) ($j['messageId'] ?? ($j['reference'] ?? '')), 'code' => 0, 'error' => '', 'provider' => 'brevo'];
        }
        return ['ok' => false, 'status' => $http, 'sid' => '', 'code' => 0, 'provider' => 'brevo',
            'error' => 'Brevo SMS: ' . mb_substr($err !== '' ? $err : (string) ($j['message'] ?? ('HTTP ' . $http)), 0, 200)];
    }

    /** kv key of the Brevo SMS account breaker (5 Oct 2026). */
    private const BREVO_SMS_PAUSE_KEY = 'notify.brevo_sms_pause';
    /** smsTest() sets this so the admin test probes Brevo even while paused. */
    private static bool $smsForce = false;

    private static function smsSend(string $toDigits, string $message): array
    {
        if (self::sendKilled()) {   // av1: no SMS provider (Brevo / Twilio) is called on staging / tests
            return ['ok' => false, 'status' => 0, 'sid' => '', 'code' => 0, 'provider' => 'none', 'error' => self::SEND_DISABLED_WHY];
        }
        $brevo = self::brevoKey();
        if ($brevo !== '' && Settings::getString('sms_driver', 'brevo') !== 'twilio') {
            /* 5 Oct 2026: an ACCOUNT-level Brevo refusal (no SMS add-on / no
               credits / IP not authorised / bad key) fails every number the
               same way - 22 in one day, each a blocking HTTP call inside the
               counter's Confirm. Pause an hour after one, then probe again.
               The admin "Send test SMS" (smsTest) always tries for real. */
            $p = self::kvGet(self::BREVO_SMS_PAUSE_KEY);
            if (is_array($p) && (int) ($p['until'] ?? 0) > time() && !self::$smsForce) {
                return ['ok' => false, 'status' => 0, 'sid' => '', 'code' => 0, 'provider' => 'brevo',
                    'error' => (string) ($p['error'] ?? 'Brevo SMS paused') . ' (paused until ' . date('H:i', (int) $p['until']) . ')'];
            }
            $res = self::brevoSms($brevo, $toDigits, $message);
            if (!$res['ok'] && ($res['status'] === 401 || $res['status'] === 402 || $res['status'] === 403
                || preg_match('/addon|credit|unrecognised IP|unauthori[sz]ed|key not found/i', $res['error']) === 1)) {
                self::kvSet(self::BREVO_SMS_PAUSE_KEY, ['until' => time() + 3600, 'error' => mb_substr($res['error'], 0, 160)]);
            } elseif ($res['ok'] && is_array($p)) {
                self::kvSet(self::BREVO_SMS_PAUSE_KEY, ['until' => 0, 'error' => '']);
            }
            return $res;
        }

        $sid   = Settings::getString('twilio_account_sid', '');
        $token = Settings::getString('twilio_auth_token', '');
        $from  = trim(Settings::getString('twilio_sms_from', ''));

        if ($sid === '' || $token === '' || $from === '') {
            return ['ok' => false, 'status' => 0, 'sid' => '', 'code' => 0,
                'error' => 'Twilio SMS is not fully configured — set twilio_account_sid, twilio_auth_token and twilio_sms_from.'];
        }

        // A numeric sender is normalised to E.164 (+digits); an alphanumeric
        // sender ID (contains letters) is kept verbatim.
        if (preg_match('/[A-Za-z]/', $from) !== 1) {
            $from = '+' . (preg_replace('/\D/', '', $from) ?? '');
        }

        $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['From' => $from, 'To' => '+' . $toDigits, 'Body' => $message]),
            CURLOPT_USERPWD        => $sid . ':' . $token,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT        => 20,
        ]);

        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        $json   = json_decode((string) $response, true);
        $sidOut = is_array($json) ? (string) ($json['sid'] ?? '') : '';

        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'status' => $status, 'sid' => $sidOut, 'code' => 0, 'error' => ''];
        }

        $twMsg  = is_array($json) ? (string) ($json['message'] ?? '') : '';
        $twCode = is_array($json) ? (int) ($json['code'] ?? 0) : 0;
        Logger::error('SMS Twilio API failed', ['status' => $status, 'code' => $twCode, 'resp' => $response, 'curl' => $curlErr], 'sms');

        return ['ok' => false, 'status' => $status, 'sid' => '', 'code' => $twCode,
            'error' => ($twMsg !== '' ? $twMsg : ('Twilio HTTP ' . $status)) . ($curlErr !== '' ? ' · ' . $curlErr : '')];
    }

    /**
     * Persist one outbound message to message_logs. Defensive: a missing
     * table (migration not yet run on live) must never break a send.
     *
     * @param array<string, mixed> $meta provider|sid|error|reason|bookingId
     */
    /**
     * Public entry for the staff WhatsApp tools (17 Sep 2026): a wa.me hand-off
     * or a refused send still gets its message_logs row (status 'skipped',
     * provider 'manual') so the log is complete — see admin/api/wa-send.php.
     */
    public static function logOutbound(string $to, string $body, string $status, array $meta = []): void
    {
        self::logMessage('whatsapp', $to, $body, $status, $meta);
    }

    /**
     * AiSensy as the ticket sender (5 Oct 2026, owner: "AiSensy default
     * rakhne, tyo matra chalcha"). While aisensy_mode = always the Meta
     * number is not tried for a ticket at all: it refuses every message
     * (131042, WABA payment method), and its "failed" row was all the booking
     * screen showed while AiSensy had in fact sent the ticket. Returns null
     * when AiSensy cannot take this send (off, mode fallback, a number it
     * does not dial) so the configured driver carries on exactly as before.
     * Once Meta billing is fixed, set aisensy_mode back to fallback.
     */
    /**
     * 29 Nov 2026: the ticket on AiSensy because WaRoute::cheaper() picked it
     * (cheaper, or Meta cannot carry it). true = AiSensy accepted it; false =
     * not sent (the caller carries on to the Meta template). Never throws.
     * Tests replace the send: fn(string $to, int $bid, string $pnr): array{success, message_id, error, how}
     */
    public static $aisCheaperHook = null;

    private static function aisensyCheaperTicket(string $number, string $message, int $bookingId, array $meta, string $why): bool
    {
        try {
            $b = Database::fetch('SELECT id, pnr FROM bookings WHERE id = :b', ['b' => $bookingId]);
            if ($b === null) {
                return false;
            }
            $pnr = (string) $b['pnr'];
            require_once __DIR__ . '/waroute.php';
            $refuse = WaRoute::aisensyRefusal('shg_ticket_image');
            if ($refuse !== '') {
                Logger::info('cheaper sender AiSensy not used: ' . $refuse, ['pnr' => $pnr], 'whatsapp');
                return false;
            }
            if (self::$aisCheaperHook !== null) {
                $r = (self::$aisCheaperHook)($number, $bookingId, $pnr);
                $to = $number;
            } else {
                if (!class_exists('AiSensyAPI') && is_file(ROOT_PATH . '/whatsapp/aisensy.php')) {
                    require_once ROOT_PATH . '/whatsapp/aisensy.php';
                }
                $to = AiSensyAPI::normalizePhone($number);
                if ($to === '') {
                    return false;
                }
                $r = AiSensyAPI::ticketTemplate($to, $bookingId, $pnr, '', false);
            }
            $ok = !empty($r['success']);
            self::logMessage('whatsapp', $to, $message, $ok ? 'sent' : 'failed', [
                'provider'  => 'aisensy',
                'bookingId' => $bookingId,
                'sid'       => (string) ($r['message_id'] ?? ''),
                'error'     => $ok ? null : 'AiSensy (cheaper pick: ' . mb_substr($why, 0, 80) . '): ' . mb_substr((string) ($r['error'] ?? 'not accepted'), 0, 150),
            ] + $meta);
            if (!$ok) {
                return false;
            }
            self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'aisensy', 'reason' => 'aisensy_cheaper', 'ref' => (string) ($r['message_id'] ?? '')];
            if (($meta['purpose'] ?? '') === 'ticket') {
                Security::rateLimit('ais_ticket', $pnr, 1, 2592000);   // the booking hook must not send a second AiSensy copy
                try {
                    require_once __DIR__ . '/waqueue.php';
                    if (WaQueue::ready()) {
                        /* qa1 (30 Nov 2026): 'aisensy image template' was 22 characters for the VARCHAR(20)
                           column - the strict-mode UPDATE failed silently and the row stayed 'pending'
                           (no delivery check, a second send on the next "hi"). 'ais …' fits. */
                        WaQueue::recordSent($bookingId, $pnr, $to, 'customer', 'ais ' . (string) ($r['how'] ?? ''), (string) ($r['message_id'] ?? ''));
                    }
                } catch (Throwable $e) {
                    Logger::warning('ticket queue row not marked sent: ' . $e->getMessage(), ['pnr' => $pnr], 'whatsapp');
                }
            }
            Logger::info('ticket sent on AiSensy (cheaper pick)', ['pnr' => $pnr, 'why' => $why], 'whatsapp');
            return true;
        } catch (Throwable $e) {
            Logger::warning('cheaper AiSensy ticket failed: ' . $e->getMessage(), ['booking' => $bookingId], 'whatsapp');
            return false;
        }
    }

    private static function whatsappAiSensyTicket(string $number, string $message, int $bookingId, array $meta): ?bool
    {
        try {
            if (!class_exists('AiSensyAPI') && is_file(ROOT_PATH . '/whatsapp/aisensy.php')) {
                require_once ROOT_PATH . '/whatsapp/aisensy.php';
            }
            if (!class_exists('AiSensyAPI') || !AiSensyAPI::enabled() || AiSensyAPI::mode() === 'off'
                || (AiSensyAPI::mode() !== 'always' && Settings::getString('whatsapp_driver', '') !== 'aisensy')) {
                return null;
            }
            $to = AiSensyAPI::normalizePhone($number);
            $b  = $to !== '' ? Database::fetch('SELECT * FROM bookings WHERE id = :b', ['b' => $bookingId]) : null;
            if ($b === null) {
                return null;
            }
            $purpose = (string) ($meta['purpose'] ?? 'ticket');
            $pnr     = (string) ($b['pnr'] ?? '');

            // What AiSensy already did for this booking's customer.
            $done = static function () use ($bookingId): ?array {
                try {
                    $q = Database::fetch(
                        "SELECT status, via, wamid, last_error FROM wa_ticket_queue
                          WHERE booking_id = :b AND role = 'customer' ORDER BY id DESC LIMIT 1",
                        ['b' => $bookingId]
                    );
                } catch (Throwable $ignored) {
                    $q = null;   // queue table not there yet
                }
                if ($q !== null && in_array((string) $q['status'], ['sent', 'delivered', 'read'], true)) {
                    return ['ok' => true, 'ref' => (string) ($q['wamid'] ?? ''), 'how' => (string) ($q['via'] ?? ''), 'err' => ''];
                }
                $m = Database::fetch(
                    "SELECT provider_ref FROM message_logs
                      WHERE booking_id = :b AND channel = 'whatsapp' AND provider = 'aisensy' AND status = 'sent'
                        AND purpose IN ('ticket', 'aisensy_ticket') ORDER BY id DESC LIMIT 1",
                    ['b' => $bookingId]
                );
                if ($m !== null) {
                    return ['ok' => true, 'ref' => (string) ($m['provider_ref'] ?? ''), 'how' => '', 'err' => ''];
                }
                return $q !== null ? ['ok' => false, 'ref' => '', 'how' => (string) ($q['via'] ?? ''), 'err' => (string) ($q['last_error'] ?? '')] : null;
            };

            $res = $purpose === 'ticket' ? $done() : null;
            $ranFlow = false;
            if ($res === null && $purpose === 'ticket') {
                // First ticket: the whole AiSensy flow (template, second number,
                // "hi" queue, seller copy). Once per PNR, so the booking.approved
                // hook that follows in events.php finds nothing left to do.
                AiSensyAPI::onBookingConfirmed($b);
                $ranFlow = true;
                $res = $done();
            }
            if ($res === null || (!$res['ok'] && !$ranFlow)) {
                // A retry or a change notice: the approved template reaches any number.
                $r   = AiSensyAPI::ticketTemplate($to, $bookingId, $pnr);
                $res = ['ok' => (bool) $r['success'], 'ref' => (string) $r['message_id'], 'how' => (string) $r['how'], 'err' => (string) $r['error']];
                if ($res['ok'] && $purpose === 'ticket' && class_exists('WaQueue') && WaQueue::ready()) {
                    WaQueue::recordSent($bookingId, $pnr, $to, 'customer', $res['how'], $res['ref']);
                }
            }

            // One row the booking screen reads (unless AiSensy / the Meta route already wrote this very message).
            $logged = $res['ok'] && $res['ref'] !== '' && Database::exists(
                "SELECT 1 FROM message_logs WHERE provider_ref = :r",
                ['r' => substr($res['ref'], 0, 64)]
            );
            if (!$logged) {
                self::logMessage('whatsapp', $to, $message, $res['ok'] ? 'sent' : 'failed', [
                    'provider'  => 'aisensy',
                    'bookingId' => $bookingId,
                    'sid'       => $res['ref'],
                    'error'     => $res['ok'] ? null : 'AiSensy: ' . ($res['err'] !== '' ? mb_substr($res['err'], 0, 230) : 'not accepted'),
                ] + $meta);
            }
            return (bool) $res['ok'];
        } catch (Throwable $e) {
            Logger::warning('AiSensy ticket send failed', ['booking' => $bookingId, 'err' => $e->getMessage()], 'whatsapp');
            return null;
        }
    }

    /**
     * The fare as the free-form WhatsApp ticket text shows it (19 Nov 2026,
     * TK-5): a Nepal NPR sale (Ticket::isNprSale - the NPR frozen on the sale,
     * switch ticket_npr_primary) reads 'रू 4,480 (₹2,800)', everything else
     * '₹2,800' exactly as before. The NPR comes from Ticket::moneyParts(), the
     * helper behind Ticket::money(), so the text matches the printed ticket.
     * Meta / AiSensy template bodies are NOT built from this (no re-approval).
     */
    public static function waAmount(array $booking, ?float $inr = null): string
    {
        $inr = $inr ?? (float) ($booking['total_amount'] ?? 0);
        try {
            if (!class_exists('Ticket')) {
                require_once __DIR__ . '/ticket.php';
            }
            $p = Ticket::moneyParts($booking, $inr);
            if (!empty($p['isNpr']) && (float) $p['npr'] > 0) {
                return 'रू ' . indianNumber((float) $p['npr']) . ' (' . inr($inr) . ')';
            }
        } catch (Throwable $e) {
            // the plain ₹ amount below
        }
        return inr($inr);
    }

    /**
     * 25 Nov 2026 (wx1): the pickup map link of the free-form WhatsApp ticket
     * texts = the payload of the ticket's own PICKUP QR (Ticket::mapQrs() row
     * 'board'), so the text and the printed QR open the same place. The
     * outbound leg gives boarding_stop / route / cities, as the ticket render
     * reads them. '' when the switch wa_pickup_map_link_on is off, the pickup
     * has no pin, or anything fails - never breaks a send.
     */
    private static function pickupMapUrl(array $booking): string
    {
        try {
            if (!Settings::getBool('wa_pickup_map_link_on', true)) {
                return '';
            }
            if (!class_exists('Ticket')) {
                require_once __DIR__ . '/ticket.php';
            }
            $bid = (int) ($booking['id'] ?? 0);
            if ($bid > 0 && (!isset($booking['boarding_stop']) || !isset($booking['route_id_for_stop']))) {
                $leg = Database::fetch(
                    "SELECT l.boarding_stop, r.from_city, r.to_city, r.id AS route_id_for_stop
                       FROM booking_legs l
                       JOIN schedules s ON s.id = l.schedule_id
                       JOIN routes r ON r.id = s.route_id
                      WHERE l.booking_id = :b AND l.leg_type = 'outbound'
                      LIMIT 1",
                    ['b' => $bid]
                );
                if ($leg !== null) {
                    $booking = array_merge($booking, $leg);
                }
            }
            foreach (Ticket::mapQrs($booking) as $q) {
                $url = (string) ($q['payload'] ?? '');
                if (($q['kind'] ?? '') === 'board' && preg_match('#^https?://\S+$#i', $url) === 1) {
                    return $url;
                }
            }
        } catch (Throwable $ignored) {
        }
        return '';
    }

    /** "📍 चढ्ने ठाउँको नक्सा · Pickup map: <url>\n", or '' when there is no map link. */
    private static function pickupMapLine(array $booking): string
    {
        $url = self::pickupMapUrl($booking);
        return ($url !== '' ? "📍 चढ्ने ठाउँको नक्सा · Pickup map: " . $url . "\n" : '') . self::nepalJourneyLines($booking);
    }

    /**
     * wx6 (25 Nov 2026, owner): a Nepal -> India ticket's WhatsApp text carries the journey -
     * office 4 pm with ID -> our auto across Jamunaha-Rupaidiha -> 6 pm bus - and that the auto
     * and the bus are ONE S Hari service (TravelGuide::nepalJourney, from the route rows).
     * Boarding at Rupaidiha: only the bus step + the one-service line. '' otherwise / on error.
     * Switch wa_np_journey_on (default on).
     */
    private static function nepalJourneyLines(array $booking): string
    {
        try {
            if (!Settings::getBool('wa_np_journey_on', true)) {
                return '';
            }
            $bid = (int) ($booking['id'] ?? 0);
            if ($bid > 0 && (!isset($booking['from_city']) || !isset($booking['boarding_stop']))) {
                $leg = Database::fetch(
                    "SELECT l.boarding_stop, r.from_city, r.to_city FROM booking_legs l
                       JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
                      WHERE l.booking_id = :b AND l.leg_type = 'outbound' LIMIT 1",
                    ['b' => $bid]
                );
                if ($leg !== null) {
                    $booking = array_merge($booking, $leg);
                }
            }
            if (!class_exists('Boarding')) {
                require_once __DIR__ . '/boarding.php';
            }
            $route = ['from_city' => (string) ($booking['from_city'] ?? ''), 'to_city' => (string) ($booking['to_city'] ?? '')];
            if ($route['from_city'] === '' || Boarding::routeDirection($route) !== 'toIndia') {
                return '';
            }
            require_once __DIR__ . '/travelguide.php';
            $j = TravelGuide::nepalJourney('ne');
            if ($j === [] || ($j['steps'] ?? []) === []) {
                return '';
            }
            $steps = $j['steps'];
            if (preg_match('/nepal\s*g[au]n[jg]/i', (string) ($booking['boarding_stop'] ?? '')) !== 1 && count($steps) > 1) {
                $steps = [end($steps)];   // boards at Rupaidiha: only the bus step
            }
            return implode("\n", $steps) . "\nℹ️ " . $j['one'] . "\n";
        } catch (Throwable) {
            return '';
        }
    }

    /** The {{1}}..{{7}} ticket template variables — public for WaTemplates. */
    public static function ticketVars(array $booking): array
    {
        return self::ticketTemplateVars($booking);
    }

    /**
     * 25 Nov 2026 (mp3-bot, P6 — live: "Route: Surat / Date: Rupaidiha / Boarding: 19 Nov 2026 / Total: SHG-2026-00963"):
     * the values in the LABELLED order a text body prints them - {1 PNR, 2 route, 3 date, 4 boarding + time, 5 seats,
     * 6 total, 7 picture} - whatever template is in force (shg_ticket_image numbers them {2 from, 3 to, 4 date, …}).
     *
     * @return array<string, string>
     */
    public static function ticketTextVars(array $booking): array
    {
        return self::ticketTemplateVars($booking, true);
    }

    /**
     * A ticket the Meta route delivered (9 Oct 2026): the "hi" queue learns
     * the customer has it, so no template follows and the seller copy only
     * goes when it really failed. Best effort, never throws.
     */
    private static function metaTicketRecorded(?int $bookingId, string $purpose, string $number, string $via, string $wamid): void
    {
        if ($bookingId === null || $bookingId <= 0 || !in_array($purpose, ['ticket', 'ticket_resend', 'ticket_update'], true)) {
            return;
        }
        try {
            if (!class_exists('WaQueue') && is_file(__DIR__ . '/waqueue.php')) {
                require_once __DIR__ . '/waqueue.php';
            }
            if (!class_exists('WaQueue') || !WaQueue::ready()) {
                return;
            }
            $pnr = (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :b', ['b' => $bookingId], '');
            if ($pnr !== '') {
                WaQueue::recordSent($bookingId, $pnr, $number, 'customer', $via, $wamid);
            }
        } catch (Throwable $ignored) {
        }
    }

    /** 'NP' / 'IN' / null for a booking's contact number — public for WaTemplates. */
    public static function bookingCountryHint(array $booking): ?string
    {
        return self::countryHint($booking);
    }

    private static function logMessage(string $channel, string $to, string $body, string $status, array $meta = []): void
    {
        /* 16 Nov 2026 (P6-11e): every WhatsApp a sender accepted is counted
           for the day (kv wa_route 'Y-m-d:all') - every send path, the bot's
           replies included, writes its row through here. One cheap upsert;
           the 80 % office note only exists while wa_global_daily_cap > 0.
           Facebook Messenger replies share this log (logOutbound, provider
           'messenger') but are not WhatsApp: never counted. */
        if ($channel === 'whatsapp' && $status === 'sent' && (string) ($meta['provider'] ?? '') !== 'messenger') {
            try {
                require_once __DIR__ . '/waroute.php';
                WaRoute::noteSent();
            } catch (Throwable $ignored) {
            }
        }
        // 4 Sep 2026: never keep a one-time code at rest. Customer OTPs and
        // staff 2FA texts read "… code: 123456 …"; the digits are masked
        // before the row is written, so admin/messages-log.php can show the
        // delivery status without handing any reader a live second factor.
        $body = preg_replace('/(code\D{0,12}?)(\d{4,8})/iu', '$1••••', $body) ?? $body;
        // 30 Oct 2026: and "कोड: 123456", "PIN: 1234", "Password: …" (admin / agent login, driver PIN, team credentials).
        try {
            require_once __DIR__ . '/wasend.php';
            $body = WaSend::maskSecrets($body);
        } catch (Throwable $ignored) {
        }
        // 24 Sep 2026: the same for a one-time link token (step-up verification,
        // document share) — the bot's reply carrying it is logged here too.
        $body = preg_replace('~([?&]t=)[A-Za-z0-9]{16,}~', '$1[hidden]', $body) ?? $body;
        /* 15 Oct 2026 (2F-logs): and the ticket keys - the download key (&k=)
           and the short ticket code (view.php?code=) each open the ticket.
           to_number stays whole: the retry cron and Resend need it. */
        $body = preg_replace('~([?&]k=)[A-Za-z0-9]{8,}~', '$1[hidden]', $body) ?? $body;
        $body = preg_replace('~(view\.php\?code=)[A-Za-z0-9]{6,}~', '$1[hidden]', $body) ?? $body;
        $row = [
            'booking_id'   => isset($meta['bookingId']) && $meta['bookingId'] ? (int) $meta['bookingId'] : null,
            'channel'      => $channel,
            'provider'     => (string) ($meta['provider'] ?? ''),
            'to_number'    => substr($to, 0, 32),
            'body'         => mb_substr($body, 0, 1000),
            'status'       => $status,
            'provider_ref' => substr((string) ($meta['sid'] ?? ''), 0, 64),
            'error'        => isset($meta['error']) && $meta['error'] !== null
                                ? mb_substr((string) $meta['error'], 0, 255)
                                : (isset($meta['reason']) ? mb_substr((string) $meta['reason'], 0, 255) : null),
        ];
        /* 17 Sep 2026 — purpose / who pressed send / which agent / media
           (database/upgrade-2026-09-wa-templates.sql). Written when given;
           on a database where that migration has not run the insert is
           retried without them, so a row is never lost to a missing column. */
        $extra = [];
        if (!empty($meta['purpose']))        { $extra['purpose']        = substr((string) $meta['purpose'], 0, 40); }
        if (!empty($meta['admin_id']))       { $extra['admin_id']       = (int) $meta['admin_id']; }
        if (!empty($meta['agent_admin_id'])) { $extra['agent_admin_id'] = (int) $meta['agent_admin_id']; }
        if (!empty($meta['media_url']))      { $extra['media_url']      = substr((string) $meta['media_url'], 0, 255); }
        /* 25 Nov 2026 (mp4): a Meta refusal that means more than this one message - 131042 (no
           billing: templates held) or 131070 (another app owns this chat: no free message to it
           for a while) - is remembered by includes/wahealth.php. Never breaks the log. */
        if ($channel === 'whatsapp' && $status === 'failed' && is_string($row['error']) && $row['error'] !== '') {
            try {
                require_once __DIR__ . '/wahealth.php';
                $mc = WaHealth::codeIn($row['error']);
                if ($mc === WaHealth::BILLING || $mc === WaHealth::THREAD) {
                    WaHealth::noteFailure($to, $mc);
                }
            } catch (Throwable $ignored) {
            }
        }
        try {
            Database::insert('message_logs', $row + $extra);
        } catch (Throwable $e) {
            if ($extra !== []) {
                try {
                    Database::insert('message_logs', $row);
                    return;
                } catch (Throwable $e2) {
                    $e = $e2;
                }
            }
            Logger::warning('message_logs insert skipped: ' . $e->getMessage(), ['channel' => $channel], $channel);
        }
    }

    /**
     * Seat list, route and travel date for a booking — used to enrich the
     * confirmation SMS / WhatsApp / email with Seat / Route / Date.
     *
     * @return array{seats: string, route: string, date: string, depTime: string}
     */
    private static function ticketFacts(array $booking): array
    {
        $facts = ['seats' => '', 'route' => '', 'date' => '', 'depTime' => '',
                  'boardingStop' => '', 'dropStop' => '', 'boardingTime' => ''];
        $bid   = (int) ($booking['id'] ?? 0);
        if ($bid <= 0) {
            return $facts;
        }

        $seatRows = Database::fetchAll(
            'SELECT seat_no FROM booking_passengers WHERE booking_id = :b ORDER BY seat_no',
            ['b' => $bid]
        );
        $seats = array_values(array_filter(array_map(static fn($r) => (string) $r['seat_no'], $seatRows)));
        /* Row-letter grid ids (LA1, LA2 …) for every message body — WhatsApp
           template {{5}}, e-mail, SMS, the .ics event and the agent copy all read
           $facts['seats']. Storage stays canonical; only this display string is
           prettified. Mode decides the private 3-across grid, so it is resolved
           from the booking; coach falls back to sleeper (seater ids no-op). */
        if (!class_exists('Seats')) { require_once __DIR__ . '/seats.php'; }
        $mode = (string) ($booking['booking_mode'] ?? '');
        if ($mode === '') {
            $mode = (string) Database::scalar('SELECT booking_mode FROM bookings WHERE id = :b LIMIT 1', ['b' => $bid], 'sharing');
        }
        $coach = (string) Database::scalar(
            'SELECT COALESCE(s.coach_type_override, r.coach_type)
               FROM booking_legs bl
               JOIN schedules s ON s.id = bl.schedule_id
               JOIN routes    r ON r.id = s.route_id
              WHERE bl.booking_id = :b ORDER BY bl.id ASC LIMIT 1',
            ['b' => $bid], 'sleeper'
        );
        $facts['seats'] = Seats::displayLabels($seats, $coach !== '' ? $coach : 'sleeper', $mode !== '' ? $mode : 'sharing');

        $leg = Database::fetch(
            'SELECT bl.travel_date, bl.boarding_stop, bl.drop_stop, r.from_city, r.to_city, r.dep_time
               FROM booking_legs bl
               JOIN schedules s ON s.id = bl.schedule_id
               JOIN routes    r ON r.id = s.route_id
              WHERE bl.booking_id = :b
              ORDER BY bl.id ASC
              LIMIT 1',
            ['b' => $bid]
        );
        if ($leg !== null) {
            $facts['route']   = trim((string) $leg['from_city']) . ' → ' . trim((string) $leg['to_city']);
            $facts['date']    = (string) $leg['travel_date'];
            $facts['depTime'] = substr((string) ($leg['dep_time'] ?? ''), 0, 5);

            // Boarding point: use the passenger's selected boarding_stop, not route origin
            $bs = trim((string) ($leg['boarding_stop'] ?? ''));
            if ($bs !== '') {
                $cityPart = trim(explode('·', $bs)[0]);
                $facts['boardingStop'] = $cityPart !== '' ? $cityPart : $bs;
                // Parse pickup time from "@ HH:MM"
                if (preg_match('/@\s*([0-2]?\d:\d{2})/', $bs, $tm)) {
                    $facts['boardingTime'] = $tm[1];
                }
            }
            $ds = trim((string) ($leg['drop_stop'] ?? ''));
            if ($ds !== '') {
                $facts['dropStop'] = trim(explode('·', $ds)[0]) ?: $ds;
            }
        }

        return $facts;
    }


    /* =================================================================
     *  Templated notifications for booking lifecycle events
     * ================================================================= */

    public static function bookingConfirmed(array $booking): void
    {
        $company   = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr       = (string) $booking['pnr'];
        $bid       = (int) ($booking['id'] ?? 0);
        $facts     = self::ticketFacts($booking);
        $amount    = inr((float) ($booking['total_amount'] ?? 0));
        $ticketUrl = Ticket::imageUrl($pnr);      // PNG first; PDF linked below

        // Journey date · departure time, when known.
        $when = $facts['date'] . ($facts['depTime'] !== '' ? ' · ' . $facts['depTime'] : '');

        /* Web Push (13 Sep 2026): "ticket ready" lands on the phone the moment
           the office confirms — one tap opens the e-ticket. Best-effort. */
        try {
            if (!class_exists('WebPush')) {
                require_once __DIR__ . '/webpush.php';
            }
            if ($bid > 0 && WebPush::enabled()) {
                WebPush::sendToBooking($bid, WebPush::tripEventPayload('ticket_ready', $pnr, $facts, $company), 'ticket_ready');
            }
        } catch (Throwable $e) {
            Logger::warning('WebPush ticket_ready failed', ['pnr' => $pnr, 'err' => $e->getMessage()]);
        }

        $subject      = 'Your ticket is confirmed · ' . $pnr;
        $factRowsHtml = '';
        if ($facts['route'] !== '') { $factRowsHtml .= '<p>Route: <strong>' . e($facts['route']) . '</strong></p>'; }
        if ($when !== '')           { $factRowsHtml .= '<p>Journey date: <strong>' . e($when) . '</strong></p>'; }
        if ($facts['seats'] !== '') { $factRowsHtml .= '<p>Seat(s): <strong>' . e($facts['seats']) . '</strong></p>'; }

        /* 15 Oct 2026 (2C-cash-due): a pay-at-boarding booking is CONFIRMED
           with the fare still owed. The ticket picture says PAYMENT DUE; the
           email said "Total paid" - now it says what is owed and where. */
        $codDue = 0.0;
        if (!empty($booking['is_cod']) && $bid > 0) {
            try {
                $codDue = max(0.0, (float) ($booking['total_amount'] ?? 0) - (float) Database::scalar(
                    "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = :b AND status = 'verified'",
                    ['b' => $bid], 0
                ));
            } catch (Throwable $e) {
                $codDue = (float) ($booking['total_amount'] ?? 0);   // unsure → never claim it was paid
            }
        }
        $totalLine = $codDue > 0
            ? '<p>Total: <strong>' . e($amount) . '</strong> — to pay in cash at the counter or when boarding: <strong>' . e(inr($codDue)) . '</strong></p>'
            : '<p>Total paid: <strong>' . e($amount) . '</strong></p>';

        $html = self::wrapEmail(
            'Booking confirmed 🎉',
            '<p>Namaste,</p>'
            . '<p>Your booking <strong>' . e($pnr) . '</strong> with ' . e($company) . ' is confirmed.</p>'
            . $factRowsHtml
            . $totalLine
            . '<p>Download your ticket any time from '
            . '<a href="' . e($ticketUrl) . '">this link</a>'
            . ' (or as a <a href="' . e(Ticket::downloadUrl($pnr)) . '">printable PDF</a>).</p>'
            . '<p>Have a safe journey.<br>' . e($company) . '</p>'
        );

        if (!empty($booking['contact_email'])) {
            // Ride-along files: an "Add to calendar" .ics and the ticket
            // PDF itself. Both best-effort — a PDF hiccup must never stop
            // the confirmation email (Ticket::issue precedent).
            $attachments = [];
            if (Settings::getBool('email_attach_ics', true)) {
                try {
                    $ics = Calendar::journeyEvent([
                        'pnr'     => $pnr,
                        'route'   => $facts['route'],
                        'date'    => $facts['date'],
                        'depTime' => $facts['depTime'],
                        'seats'   => $facts['seats'],
                    ]);
                    if ($ics !== null) {
                        $attachments[] = ['name' => 'journey-' . $pnr . '.ics', 'mime' => 'text/calendar; charset=UTF-8; method=PUBLISH', 'data' => $ics];
                    }
                } catch (Throwable $e) {
                    Logger::error('ICS attach failed: ' . $e->getMessage(), ['pnr' => $pnr], 'mail');
                }
            }
            if ($bid > 0 && Settings::getBool('email_attach_pdf', true)) {
                try {
                    $pdfFile = Ticket::pdfPath($bid);
                    $size    = @filesize($pdfFile);
                    if (is_file($pdfFile) && $size !== false && $size > 0 && $size < 4 * 1024 * 1024) {
                        $attachments[] = ['name' => 'ticket-' . $pnr . '.pdf', 'mime' => 'application/pdf', 'data' => (string) file_get_contents($pdfFile)];
                    }
                } catch (Throwable $e) {
                    Logger::error('PDF attach failed: ' . $e->getMessage(), ['pnr' => $pnr], 'mail');
                }
            }
            self::email((string) $booking['contact_email'], $subject, $html, '', $attachments);
        }

        // WhatsApp details: boarding_stop with pickup time (NOT route origin).
        $waBoard = $facts['boardingStop'] !== '' ? $facts['boardingStop'] : ($facts['route'] !== '' ? explode(' → ', $facts['route'])[0] : '');
        $waDrop  = $facts['dropStop'] !== '' ? $facts['dropStop'] : ($facts['route'] !== '' ? (explode(' → ', $facts['route'])[1] ?? '') : '');
        $waTime  = '';
        if ($facts['boardingTime'] !== '') {
            $waTime = date('g:i A', strtotime($facts['boardingTime']));
        } elseif ($facts['depTime'] !== '') {
            $waTime = date('g:i A', strtotime($facts['depTime']));
        }
        // Nepali date
        $waDateNep = '';
        if ($facts['date'] !== '') {
            $months = [1=>'जनवरी','फेब्रुअरी','मार्च','अप्रिल','मे','जुन',
                       'जुलाई','अगस्ट','सेप्टेम्बर','अक्टोबर','नोभेम्बर','डिसेम्बर'];
            $ts = strtotime($facts['date']);
            if ($ts !== false) {
                $nd = strtr((string) date('d', $ts), ['0'=>'०','1'=>'१','2'=>'२','3'=>'३','4'=>'४','5'=>'५','6'=>'६','7'=>'७','8'=>'८','9'=>'९']);
                $nm = $months[(int) date('n', $ts)] ?? '';
                $ny = strtr(date('Y', $ts), ['0'=>'०','1'=>'१','2'=>'२','3'=>'३','4'=>'४','5'=>'५','6'=>'६','7'=>'७','8'=>'८','9'=>'९']);
                $waDateNep = $nd . ' ' . $nm . ' ' . $ny;
            }
        }

        // WhatsApp: bilingual Nepali message with dynamic boarding data.
        if (Settings::getBool('whatsapp_notify_customer', true) && self::usablePhone($booking['contact_phone'] ?? '') !== '') {
            /* 15 Oct 2026 (2C-links): the short View link (always the current
               ticket) and the printable PDF ride under the picture link. */
            $viewUrl = '';
            if ($bid > 0) {
                try {
                    if (!class_exists('TicketLink')) {
                        require_once __DIR__ . '/ticketlink.php';
                    }
                    $viewUrl = TicketLink::ready() ? TicketLink::forBooking($bid) : '';
                } catch (Throwable $e) {
                    $viewUrl = '';
                }
            }
            $text = "नमस्कार 🙏\n\n"
                  . $company . " बाट तपाईंको बस टिकट सफलतापूर्वक बुक भएको छ।\n\n"
                  . "बुकिङ नं.: " . $pnr . "\n"
                  . ($waBoard !== '' ? "चढ्ने ठाउँ: " . $waBoard . "\n" : '')
                  . ($waTime !== '' ? "समय: " . $waTime . "\n" : '')
                  . self::pickupMapLine($booking)
                  . ($waDrop !== '' ? "गन्तव्य: " . $waDrop . "\n" : '')
                  . ($facts['seats'] !== '' ? "सिट: " . $facts['seats'] . "\n" : '')
                  . ($waDateNep !== '' ? "यात्रा मिति: " . $waDateNep . "\n" : '')
                  . "\nजम्मा: " . self::waAmount($booking) . "\n\n"
                  . "तपाईंको E-Ticket: " . $ticketUrl . "\n"
                  . ($viewUrl !== '' ? "हेर्नुहोस् / View: " . $viewUrl . "\n" : '')
                  . "PDF: " . Ticket::downloadUrl($pnr) . "\n\n"
                  . "धन्यवाद।\n" . $company;
            $mediaUrl = Settings::getBool('whatsapp_send_pdf', true) ? $ticketUrl : null;

            // Variables for the approved WhatsApp template, used only when
            // twilio_content_sid is configured (see whatsappTwilio()). Built
            // by ticketTemplateVars() so the manual Resend button sends the
            // identical contract — {{7}} carries the ticket PNG regardless of
            // whatsapp_send_pdf, which only governs the free-form path where
            // media is a real attachment.
            $templateVars = self::ticketTemplateVars($booking);

            // $bid ties the message_logs row to the booking, which is what
            // lets admin/messages-log.php name the customer who missed their
            // ticket and lets cron/whatsapp-retry.php find it again later.
            self::whatsapp((string) $booking['contact_phone'], $text, $mediaUrl, self::countryHint($booking), $templateVars, $bid > 0 ? $bid : null, ['purpose' => 'ticket']);

            // 19 Nov 2026 (WA-1): the booking's second number (India <-> Nepal) gets the same ticket.
            self::ticketToAltNumber($booking, $text, $mediaUrl, $templateVars, $bid);
        }

        $office = Settings::getString('admin_whatsapp', Settings::officePhone());
        if (Settings::getBool('whatsapp_notify_admin', true) && trim($office) !== '') {
            self::staffBookingWhatsApp($office, 'Booking confirmed',
                implode(' · ', array_filter([$pnr, $facts['route'], $when, $facts['seats'], $amount])),
                $bid, 'booking_office_confirmed');
        }

        // SMS: compact plain text carrying the required Ticket No / Seat /
        // Route / Date. Sent only when the SMS channel is enabled.
        if (Settings::getBool('sms_notify_customer', true) && !empty($booking['contact_phone'])) {
            $sms = $company . ': Ticket ' . $pnr . ' CONFIRMED.'
                 . ($facts['seats'] !== '' ? ' Seat ' . $facts['seats'] . '.' : '')
                 . ($facts['route'] !== '' ? ' ' . $facts['route'] . '.' : '')
                 . ($facts['date']  !== '' ? ' ' . $when . '.' : '')
                 . ' Ticket: ' . $ticketUrl;
            self::sms((string) $booking['contact_phone'], $sms, self::countryHint($booking), $bid);
        }
    }

    /**
     * The ticket to the booking's SECOND number (bookings.alt_phone, 19 Nov
     * 2026, WA-1): a Nepal family often gives an Indian and a Nepali mobile.
     * Its own country (alt_country_code, else the booking's), the same
     * ladder as the customer (free in its window, else the approved ticket
     * template), purpose 'ticket_alt'. Only while AiSensy is not the ticket
     * sender (AiSensy's own hook queues the second number itself), at most
     * once per booking and number (the "hi" queue row records it), and
     * whatever does not arrive waits in that queue for this number's next
     * message (WaQueue::afterNotify). Switch: wa_ticket_alt_on (default 1).
     * Never throws.
     */
    private static function ticketToAltNumber(array $booking, string $text, ?string $mediaUrl, array $templateVars, int $bid): void
    {
        try {
            if ($bid <= 0 || !Settings::getBool('wa_ticket_alt_on', true)) {
                return;
            }
            if (!array_key_exists('alt_phone', $booking)) {
                $row = Database::fetch('SELECT alt_phone, alt_country_code FROM bookings WHERE id = :b', ['b' => $bid]);
                $booking += (array) $row;
            }
            $alt = self::usablePhone($booking['alt_phone'] ?? '');
            if ($alt === '') {
                return;
            }
            require_once __DIR__ . '/waroute.php';
            $cc   = WaRoute::hintDigits((string) ($booking['alt_country_code'] ?? ''));
            $hint = $cc === '977' ? 'NP' : ($cc === '91' ? 'IN' : self::countryHint($booking));
            $to   = self::intlDigits($alt, $hint);
            if ($to === '' || strlen($to) < 11 || $to === self::whatsappNumberFor($booking)) {
                return;
            }
            require_once __DIR__ . '/waqueue.php';
            if (!WaQueue::metaOnly() || WaQueue::alreadyHas($bid, $to)) {
                return;
            }
            self::whatsapp($to, $text, $mediaUrl, null, $templateVars, $bid, ['purpose' => 'ticket_alt']);
        } catch (Throwable $e) {
            Logger::warning('second-number ticket failed: ' . $e->getMessage(), ['booking' => $bid], 'whatsapp');
        }
    }

    public static function paymentRejected(array $booking, string $reason): void
    {
        $company = Settings::getString('company_name', APP_NAME);
        $pnr     = (string) $booking['pnr'];

        $html = self::wrapEmail(
            'Payment could not be verified',
            '<p>Namaste,</p>'
            . '<p>We could not verify the payment for booking <strong>' . e($pnr) . '</strong>.</p>'
            . '<p>Reason: ' . e($reason) . '</p>'
            . '<p>Please re-submit your payment proof or contact us at '
            . e(Settings::officePhone()) . '.</p>'
            . '<p>' . e($company) . '</p>'
        );

        if (!empty($booking['contact_email'])) {
            self::email((string) $booking['contact_email'], 'Action needed · ' . $pnr, $html);
        }

        if (Settings::getBool('whatsapp_notify_customer', true) && self::usablePhone($booking['contact_phone'] ?? '') !== '') {
            $text = "🚌 " . $company . "\n"
                  . "बुकिङ " . $pnr . ": भुक्तानी पुष्टि हुन सकेन।\n"
                  . "कारण: " . $reason . "\n"
                  . "कृपया भुक्तानीको प्रमाण फेरि पठाउनुहोस् वा फोन गर्नुहोस्: " . Settings::officePhone() . "।";
            self::whatsapp((string) $booking['contact_phone'], $text, null, self::countryHint($booking), [
                '1' => $pnr,
                '2' => $reason !== '' ? $reason : '-',
                '3' => Settings::officePhone(),
            ], (int) ($booking['id'] ?? 0) ?: null, ['template_name' => 'shg_payment_rejected', 'purpose' => 'payment_rejected']);
        }
    }

    /**
     * A new booking has just been placed — alert admin (WhatsApp + email
     * if configured). Falls back to a click-to-chat link stored in the
     * app log so a staff member can send it in one tap.
     */
    /**
     * A one-line note to the office (21 Sep 2026, owner: "admin update de
     * rakhos").
     *
     * A SALE already reaches the office: BookingService::create emits
     * booking.created and bookingReceived() alerts them. A CORRECTION did
     * not. A name changed in the WhatsApp chat wrote an audit row and
     * nothing else, so the desk could hand a boarding list to the driver
     * with a name that had been corrected an hour earlier and never know
     * it had moved.
     *
     * Deliberately best-effort and deliberately quiet: it never throws, it
     * is logged under its own purpose so it can never be mistaken for a
     * passenger's ticket by the retry cron, and it obeys the same
     * whatsapp_notify_admin switch every other office alert does.
     */
    public static function adminNote(string $headline, array $facts = [], ?int $bookingId = null): void
    {
        try {
            if (!Settings::getBool('whatsapp_notify_admin', true)) {
                return;
            }
            $adminPhone = Settings::getString('admin_whatsapp', Settings::officePhone());
            if (trim($adminPhone) === '') {
                return;
            }
            $lines = [$headline];
            foreach ($facts as $k => $v) {
                $v = trim((string) $v);
                if ($v !== '') {
                    $lines[] = $k . ': ' . $v;
                }
            }
            self::whatsapp($adminPhone, implode("\n", $lines), null, null, [],
                $bookingId !== null && $bookingId > 0 ? $bookingId : null,
                ['purpose' => 'admin_note']);
        } catch (Throwable $e) {
            Logger::warning('Admin note not sent: ' . $e->getMessage(), [], 'whatsapp');
        }
    }

    public static function bookingReceived(array $booking): void
    {
        $company    = Settings::getString('company_name', APP_NAME);
        $adminPhone = Settings::getString('admin_whatsapp', Settings::officePhone());
        $adminEmail = Settings::getString('admin_email', Settings::getString('company_email', ''));
        $pnr        = (string) $booking['pnr'];

        $lines = [
            "🎫 नयाँ बुकिङ " . $pnr,
            "जम्मा: " . inr((float) $booking['total_amount']),
            "फोन: " . ($booking['contact_phone'] ?? '—'),
            "तरिका: " . strtoupper((string) ($booking['payment_method'] ?? 'upi')),
            "जाँच्नुहोस्: " . appUrl('admin/payments.php?pnr=' . urlencode($pnr)),
        ];
        $text = implode("\n", $lines);

        if (Settings::getBool('whatsapp_notify_admin', true) && $adminPhone !== '') {
            self::whatsapp($adminPhone, $text);
        }

        if ($adminEmail !== '') {
            $html = self::wrapEmail('New booking · ' . $pnr,
                '<p>A customer has just placed a booking.</p><pre style="font-family:monospace;font-size:13px">' . e($text) . '</pre>');
            self::email($adminEmail, 'New booking · ' . $pnr, $html);
        }
    }

    /**
     * Customer cancelled a confirmed booking — alert admin so the refund
     * can be actioned.
     */
    public static function bookingCancelled(array $booking, array $refund): void
    {
        $company    = Settings::getString('company_name', APP_NAME);
        $adminPhone = Settings::getString('admin_whatsapp', Settings::officePhone());
        $pnr        = (string) $booking['pnr'];

        if (Settings::getBool('whatsapp_notify_customer', true) && self::usablePhone($booking['contact_phone'] ?? '') !== '') {
            $text = "🚌 " . $company . "\n"
                  . "बुकिङ " . $pnr . " रद्द भयो।\n"
                  . "फिर्ता: " . inr((float) ($refund['amount'] ?? 0)) . " (" . (int) ($refund['percent'] ?? 0) . "%)\n"
                  . ($refund['reason'] ?? '');
            $cFacts = self::ticketFacts($booking);

            // 5 Oct 2026: also on AiSensy's approved template while Meta refuses templates.
            $aisSent = false;
            try {
                if (!class_exists('AiSensyAPI') && is_file(ROOT_PATH . '/whatsapp/aisensy.php')) {
                    require_once ROOT_PATH . '/whatsapp/aisensy.php';
                }
                if (class_exists('AiSensyAPI')) {
                    $aisSent = AiSensyAPI::cancellationFor($booking, (float) ($refund['amount'] ?? 0));
                }
            } catch (Throwable $e) {
                Logger::warning('AiSensy cancellation notice failed', ['pnr' => $pnr, 'err' => $e->getMessage()]);
            }
            // On the AiSensy driver the line below would be a second copy of the same notice.
            if (!$aisSent || Settings::getString('whatsapp_driver', '') !== 'aisensy') {
                self::whatsapp((string) $booking['contact_phone'], $text, null, self::countryHint($booking), [
                    '1' => $pnr,
                    '2' => $cFacts['route'] !== '' ? $cFacts['route'] : '-',
                    '3' => $cFacts['date']  !== '' ? $cFacts['date']  : '-',
                    '4' => inr((float) ($refund['amount'] ?? 0)) . ' (' . (int) ($refund['percent'] ?? 0) . '%)',
                ], (int) ($booking['id'] ?? 0) ?: null, ['template_name' => 'shg_booking_cancelled', 'purpose' => 'booking_cancelled']);
            }
        }

        if (Settings::getBool('whatsapp_notify_admin', true) && $adminPhone !== '') {
            $text = "🚫 बुकिङ " . $pnr . " ग्राहकले रद्द गरे।\n"
                  . "फिर्ता: " . inr((float) ($refund['amount'] ?? 0)) . " (" . (int) ($refund['percent'] ?? 0) . "%)\n"
                  . "फोन: " . ($booking['contact_phone'] ?? '—');
            self::whatsapp($adminPhone, $text);
        }
    }

    /**
     * A passenger undid a QuickBot one-tap ticket inside the free window
     * (7 Sep 2026). Nothing was paid and the seat is already back in the
     * pool, so the "CANCELLED · Refund ₹0.00 (0%)" wording above would only
     * alarm them, and the office does not need a refund alert for money that
     * never arrived — the desk sees it in the admin bell and the register.
     * The passenger gets one short confirmation; the selling agent's
     * "commission reversed" copy still goes out from agentBookingCancelled().
     */
    public static function bookingUndone(array $booking): void
    {
        if (!Settings::getBool('whatsapp_notify_customer', true) || empty($booking['contact_phone'])) {
            return;
        }
        $company = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr     = (string) ($booking['pnr'] ?? '');
        $text = "↩️ " . $company . "\n"
              . "टिकट " . $pnr . " रद्द भयो — केही तिर्नु पर्दैन।\n"
              . "फेरि बुक गर्न सक्नुहुन्छ: " . appUrl('');
        self::whatsapp((string) $booking['contact_phone'], $text, null, self::countryHint($booking));
    }

    /* =================================================================
     *  Automation layer — customer acks, admin alerts, agent messages.
     *
     *  All of these are fired by EventBus listeners (includes/events.php)
     *  from post-commit positions. Every method degrades to a no-op when
     *  its Settings toggle is off or the recipient has no usable number.
     * ================================================================= */

    /**
     * A phone we may actually message: placeholder numbers written by
     * counter sales ('0000000000') and empty strings both count as none.
     */
    /* PUBLIC since 8 Sep 2026 so the ADMIN UI can ask the same question. The
       placeholder was suppressed on every passenger-facing surface (WhatsApp,
       the PNG ticket, the Chalani PDF, the Brain) but not in the office: the
       booking page rendered a live wa.me/910000000000 button, so "WhatsApp
       Passenger" on a walk-in messaged a stranger about someone else's trip. */
    public static function usablePhone(mixed $phone): string
    {
        $phone  = trim((string) $phone);
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if ($digits === '' || preg_match('/^0+$/', $digits)) {
            return '';
        }
        return $phone;
    }

    /**
     * The counter agent who sold this booking (admins row), or null for
     * online bookings. Never throws.
     *
     * @return array{id: int, name: string, phone: string, email: string, code: string}|null
     */
    private static function agentFor(array $booking): ?array
    {
        $adminId = (int) ($booking['sold_by_admin_id'] ?? 0);
        if ($adminId <= 0) {
            return null;
        }

        try {
            $row = Database::fetch(
                'SELECT id, full_name, phone, email FROM admins WHERE id = :id AND is_active = 1 LIMIT 1',
                ['id' => $adminId]
            );
            if ($row === null) {
                return null;
            }

            require_once __DIR__ . '/agentwallet.php';
            $code = '';
            try {
                $code = AgentWallet::agentCodeLabel($adminId);
            } catch (Throwable $ignored) {
            }
            /* 17 Sep 2026: the agent's WhatsApp number (profile whatsapp, else
               admins.phone) AND its country — a Nepali agent used to be
               dialled as +91 because only bookings knew their country. */
            $phone = self::usablePhone($row['phone'] ?? '');
            $hint  = null;
            try {
                require_once __DIR__ . '/watemplates.php';
                $rc = WaTemplates::agentRecipient($adminId);
                if ($rc['digits'] !== '' && self::usablePhone($rc['digits']) !== '') {
                    $phone = self::usablePhone($rc['digits']);
                }
                $hint = $rc['hint'];
            } catch (Throwable $ignored) {
            }

            return [
                'id'    => (int) $row['id'],
                'name'  => (string) ($row['full_name'] ?? ''),
                'phone' => $phone,
                'email' => (string) ($row['email'] ?? ''),
                'code'  => $code,
                'hint'  => $hint,
            ];
        } catch (Throwable $e) {
            Logger::error('agentFor failed: ' . $e->getMessage(), ['admin_id' => $adminId], 'automation');
            return null;
        }
    }

    /**
     * Customer ack the moment an ONLINE booking is placed: PNR + how to
     * finish paying. (COD bookings confirm instantly and get
     * bookingConfirmed instead.)
     */
    public static function bookingPlaced(array $booking): void
    {
        if (!Settings::getBool('notify_customer_on_create', true)) {
            return;
        }

        $coSale  = Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''));
        $company = (string) $coSale['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr     = (string) ($booking['pnr'] ?? '');
        $total   = (float) ($booking['total_amount'] ?? 0);
        $amount  = inr($total);
        /* app1226: an advance booking asks for its advance only - the text said the whole fare, its picture and button ₹500 */
        require_once __DIR__ . '/advancepay.php';
        $ask     = AdvancePay::askNow($booking);
        $askTxt  = $ask + 0.009 < $total ? inr($ask) : $amount;
        $phone   = self::usablePhone($booking['contact_phone'] ?? '');

        if (Settings::getBool('whatsapp_notify_customer', true) && $phone !== '') {
            $upiId   = Settings::getString('upi_id', '');
            $hint    = self::countryHint($booking);
            /* qa1 (30 Nov 2026): a NEPAL sale (NPR frozen, Nepal desk / company) is told to pay the
               Nepal QR only - never "UPI: … Or scan the QR above" over an India UPI QR a passenger
               in Nepal cannot use (the bot path, AiTools::nepalPay, already did this since fx4).
               PayQr::nepalPayFor = the ticket's own QR (desk's, else the NP default), its wallet
               word, the रू due and the PNR for the remarks (a merchant QR carries no reference).
               pay-image.php draws that Nepal QR for such a sale. Switch wa_nepal_no_upi_qr_on. */
            $npPay = null;
            try {
                require_once __DIR__ . '/payqr.php';
                $npPay = $total > 0 ? PayQr::nepalPayFor($booking, $total) : null;
            } catch (Throwable $e) {
                $npPay = null;
            }
            // WhatsApp only auto-links http(s), not upi:// — send the
            // tappable pay.php redirect that turns into upi://pay on tap.
            /* pay1 (30 Nov 2026): with the one payment page (pay_one_page_on) the link carries the ticket's own
               key - this message goes to the booking's own number - so it opens the owner's page. */
            $onePay = Settings::getBool('pay_one_page_on', false);
            $payUrl = ($npPay !== null || ($upiId !== '' && $total > 0))
                    ? ($onePay ? shg_pay_url($pnr, true) : appUrl('pay.php?pnr=' . urlencode($pnr)))
                    : '';
            // Ticket-look PNG with the big UPI-pay QR + amount (a Nepal sale: the Nepal QR, रू and
            // the PNR for the remarks), so the customer sees a scannable image the moment the
            // WhatsApp message opens (no typing, no copy-paste).
            $payImg = ($npPay !== null ? $npPay['file'] !== '' : ($upiId !== '' && $total > 0))
                    ? appUrl('pay-image.php?pnr=' . urlencode($pnr))
                    : null;

            $text = "🚌 " . $company . "\n"
                  . "तपाईंको बुकिङ प्राप्त भयो! बुकिङ नं.: " . $pnr . "\n"
                  . "जम्मा: " . ($npPay !== null ? 'रू ' . indianNumber((float) $npPay['npr']) . ' (' . $amount . ')' : $amount) . "\n"
                  . ($askTxt !== $amount ? "अहिले तिर्ने अग्रिम: " . $askTxt . " (फिर्ता हुँदैन)\nबाँकी " . inr($total - $ask) . " बस चढ्दा वा online\n" : '');

            if ($npPay !== null) {
                /* "eSewa: 98… · रू 4,500" when the id can be typed into a wallet, else "Fonepay QR: रू 3,520" */
                $text .= "\n💰 यहाँ तिर्नुहोस् · Pay Here\n"
                       . (PayQr::payeeTypeable($npPay['kind'], $npPay['payee'])
                           ? $npPay['kind'] . ": " . $npPay['payee'] . " · रू " . indianNumber((float) $npPay['npr'])
                           : $npPay['kind'] . " QR: रू " . indianNumber((float) $npPay['npr'])) . "\n"
                       . PayQr::remarksNote($pnr) . "\n";
                if ($payImg !== null) {
                    $text .= "माथिको QR स्क्यान गर्नुहोस् · Scan the QR above\n";
                }
                $text .= "QR / तिर्ने तरिका · Pay page:\n" . $payUrl . "\n\n";
            } elseif ($upiId !== '') {
                $text .= "\n💰 यहाँ तिर्नुहोस् · Pay Here\n"
                       . "UPI: " . $upiId . "\n";
                if ($payUrl !== '') {
                    $text .= "टेप गरेर तिर्नुहोस्:\n" . $payUrl . "\n";
                }
                $text .= "माथिको QR स्क्यान गर्नुहोस् · Or scan the QR above\n\n";
            }

            /* 19 Nov 2026 (blueprint: "eSewa with the NPR amount"): a Nepal-number passenger on an
               INDIA sale also sees the eSewa id and the fare in रू (INR x npr_per_inr).
               qa1 (30 Nov 2026): that is the India company's own eSewa (companyFor()['payEsewa']) -
               the Nepal company's QR / terminal (PayQr) belongs to Nepal sales only, which got the
               Nepal block above. With wa_nepal_no_upi_qr_on = 0 a Nepal sale keeps the old line
               (resolver payee + wallet word) under the UPI block, as before. */
            $esewa     = trim((string) ($coSale['payEsewa'] ?? ''));
            $frozenNpr = strtoupper((string) ($booking['fx_currency'] ?? '')) === 'NPR' && (float) ($booking['fx_total'] ?? 0) > 0;
            $saleNp    = ($coSale['saleEntity'] ?? 'IN') === 'NP' || ($coSale['entity'] ?? 'IN') === 'NP' || $frozenNpr;
            $npKind    = 'eSewa';
            if ($npPay === null && $saleNp && $total > 0) {
                try {
                    require_once __DIR__ . '/payqr.php';
                    $npR    = PayQr::resolve($booking, 'NP', $esewa);
                    $esewa  = trim((string) $npR['payee']);
                    $npKind = (string) $npR['kind'];
                } catch (Throwable $e) {
                    // keep the company's own eSewa id
                }
            }
            if ($npPay === null && ($saleNp || $hint === 'NP') && $esewa !== '' && $total > 0) {
                $npr = $frozenNpr ? round((float) $booking['fx_total']) : round($total * Settings::getFloat('npr_per_inr', 1.6));
                $text .= $npKind . ": " . $esewa . " · रू " . indianNumber((float) $npr) . "\n\n";
            }

            $text .= "भुक्तानी पछि प्रमाण अपलोड गर्नुहोस्:\n"
                   . ($onePay ? shg_pay_url($pnr, true) : appUrl('')) . "\n"   // pay1: the proof goes on the same pay page
                   . "सहयोग: " . Settings::officePhone();
            $facts = self::ticketFacts($booking);
            $bidP  = (int) ($booking['id'] ?? 0);

            /* WA-7 phase 1 / ON-1 (19 Nov 2026): inside the customer's 24 h
               window the message carries ONE "Pay ₹X" button (exact amount)
               under the pay QR picture - a gateway page when one is switched
               on (PaymentAdapters::redirectUrl), else pay.php. Direct UPI only,
               no WhatsApp Payments; the office still verifies every payment.
               Switch: wa_pay_cta_on (default 1). Anything else: the old path. */
            if (self::payCtaSend($booking, $phone, $hint, $text, $payImg, $total,
                    $npPay !== null ? 'Pay रू ' . indianNumber((float) $npPay['npr']) : '')) {
                // sent with the button
            } else {
                $meta = ['template_name' => 'shg_booking_received', 'purpose' => 'booking_received'];
                // WA-2: outside the window the registry's shg_pay_request (URL button to pay.php) once APPROVED.
                try {
                    require_once __DIR__ . '/watplmeta.php';
                    $pt = WaTplMeta::forPurpose('pay', [
                        'amount' => $askTxt,
                        'seat'   => $facts['seats'],
                        'date'   => $facts['date'] !== '' ? formatDate($facts['date'], 'j M Y') : '',
                        'pnr'    => $pnr,
                    ]);
                    if ($pt !== null) {
                        $meta['meta_tpl'] = $pt;
                    }
                } catch (Throwable $ignored) {
                }
                self::whatsapp($phone, $text, $payImg, $hint, [
                    '1' => $pnr,
                    '2' => $facts['route'] !== '' ? $facts['route'] : '-',
                    '3' => $facts['date']  !== '' ? $facts['date']  : '-',
                    '4' => $askTxt,
                ], $bidP ?: null, $meta);
            }
        }

        if (!empty($booking['contact_email'])) {
            $html = self::wrapEmail(
                'Booking received',
                '<p>Namaste,</p>'
                . '<p>Your booking <strong>' . e($pnr) . '</strong> is registered.</p>'
                . '<p>Amount: <strong>' . e($amount) . '</strong></p>'
                . ($askTxt !== $amount ? '<p>Pay now (advance, non-refundable): <strong>' . e($askTxt) . '</strong> - the rest at boarding or online.</p>' : '')
                . '<p>Please upload your payment proof on the website to confirm your seat. '
                . 'Your seats are held for a limited time.</p>'
                . '<p>' . e($company) . '</p>'
            );
            self::email((string) $booking['contact_email'], 'Booking received · ' . $pnr, $html);
        }
    }

    /**
     * The "Pay ₹X" button message (19 Nov 2026, WA-7 phase 1 / ON-1): Meta's
     * interactive cta_url on the bot number, only inside this number's 24 h
     * window (Meta refuses interactive messages outside it). Header = the
     * pay QR picture with the exact amount; button = the first redirect
     * gateway (PaymentAdapters::redirectUrl) else pay.php?pnr=. True when
     * Meta accepted it (logged + journalled like any send); false = the
     * caller keeps its old text / template path. Never throws.
     */
    public static function payCtaSend(array $booking, string $phone, ?string $hint, string $text, ?string $payImg, float $total, string $btnLabel = ''): bool
    {
        try {
            if (self::sendKilled()) {   // av1: staging / test kill switch - bookingPlaced() then falls back to whatsapp(), which logs 'skipped'
                return false;
            }
            $pnr = (string) ($booking['pnr'] ?? '');
            if (!Settings::getBool('wa_pay_cta_on', true) || $pnr === '' || $total <= 0 || trim($text) === '' || mb_strlen($text) > 1024) {
                return false;
            }
            require_once __DIR__ . '/waroute.php';
            $number = self::intlDigits($phone, $hint);
            if ($number === '' || !WaRoute::metaOn() || !WaRoute::metaReady() || !WaRoute::metaWindowOpen($number)) {
                return false;
            }
            $due = $total;
            if ((int) ($booking['id'] ?? 0) > 0) {
                try {
                    require_once __DIR__ . '/payadapter.php';
                    $due = PaymentAdapters::due($booking + ['total_amount' => $total]);
                } catch (Throwable $e) {
                    $due = $total;
                }
            }
            if ($due <= 0) {
                return false;
            }
            $url = '';
            if (Settings::getBool('pay_one_page_on', false)) {
                /* pay1: the one payment page (keyed: the booking's own number) - it offers the card / bank page
                   only where that fits (owner, India sale, nothing part-paid), so a Nepal sale is never sent
                   to the ₹ bank page */
                $url = shg_pay_url($pnr, true);
            } else {
                try {
                    require_once __DIR__ . '/payadapter.php';
                    $url = PaymentAdapters::redirectUrl($booking);
                } catch (Throwable $e) {
                    $url = '';
                }
                if ($url === '' && (trim(Settings::getString('upi_id', '')) !== '' || trim(Settings::getString('esewa_id', '')) !== '')) {
                    $url = appUrl('pay.php?pnr=' . urlencode($pnr));
                }
            }
            if ($url === '') {
                return false;
            }
            $btn = $btnLabel !== '' ? mb_substr($btnLabel, 0, 20) : 'Pay ' . inr($due);   // qa1: a Nepal sale's button says रू
            $img = ($payImg !== null && preg_match('~^https://~i', $payImg) === 1) ? $payImg : null;
            require_once ROOT_PATH . '/whatsapp/api.php';
            $r = sendWhatsAppCtaUrl($number, $text, $btn, $url, $img);
            if (!$r['success'] && $img !== null) {
                $r = sendWhatsAppCtaUrl($number, $text, $btn, $url);   // the picture was the problem
            }
            if (!$r['success']) {
                Logger::info('pay button not accepted: ' . (string) ($r['error'] ?? ''), ['pnr' => $pnr], 'whatsapp');
                return false;
            }
            self::$journal[] = ['to' => $number, 'ok' => true, 'link' => null, 'driver' => 'cloud_api', 'reason' => 'meta_free', 'ref' => (string) $r['message_id']];
            self::logMessage('whatsapp', $number, $text . "\n[" . $btn . '] ' . $url, 'sent', [
                'provider'  => 'cloud_api', 'bookingId' => (int) ($booking['id'] ?? 0) ?: null,
                'sid'       => (string) $r['message_id'], 'purpose' => 'booking_received',
                'media_url' => $img,
            ]);
            WaRoute::count('free');
            return true;
        } catch (Throwable $e) {
            Logger::warning('pay button send failed: ' . $e->getMessage(), [], 'whatsapp');
            return false;
        }
    }

    /**
     * Payment proof landed (UTR typed and/or screenshot uploaded) — ping
     * the admin to review it, and reassure the customer.
     *
     * Deduped per booking per hour (the checkout posts UTR and screenshot
     * as two separate calls) via the automation_log claim.
     */
    public static function paymentProofUploaded(array $booking, string $kind = ''): void
    {
        if (!Settings::getBool('notify_proof_uploaded', true)) {
            return;
        }

        $bid = (int) ($booking['id'] ?? 0);
        $pnr = (string) ($booking['pnr'] ?? '');

        // Toggle checked above, THEN the exactly-once claim (contract).
        if (class_exists('EventBus') && !EventBus::claim('proofalert:' . $bid . ':' . date('YmdH'), 'booking.payment_uploaded')) {
            return;
        }

        $adminPhone = Settings::getString('admin_whatsapp', Settings::officePhone());
        $adminEmail = Settings::getString('admin_email', Settings::getString('company_email', ''));
        $reviewUrl  = appUrl('admin/payments.php?pnr=' . urlencode($pnr));

        $text = "🧾 भुक्तानी प्रमाण अपलोड भयो · " . $pnr . "\n"
              . "जम्मा: " . inr((float) ($booking['total_amount'] ?? 0)) . "\n"
              . ($kind !== '' ? "प्रमाण: " . $kind . "\n" : '')
              . "जाँच्नुहोस्: " . $reviewUrl;

        /* 9 Oct 2026 (anti-fake): a HIGH payment-risk score is said in the
           office message and rings the panel bell. Advisory only - nothing is
           rejected or held; a person opens the queue and decides. Never fails
           the alert itself. */
        try {
            require_once __DIR__ . '/paymentrisk.php';
            $risk = $bid > 0 ? PaymentRisk::score($bid) : null;
            if ($risk !== null && ($risk['level'] ?? '') === 'high') {
                $codes = implode(', ', array_slice(array_filter(explode(',', (string) $risk['codes'])), 0, 5));
                $text .= "\n⚠️ HIGH RISK: " . $codes . ' (' . (int) $risk['score'] . ')';
                if (Settings::getBool('fraud_alert_high_risk', true)) {
                    require_once __DIR__ . '/adminalerts.php';
                    AdminAlerts::push('pay_risk', '⚠️ High-risk payment ' . $pnr, PaymentRisk::codesHuman($risk, 4),
                        '/admin/booking-view.php?pnr=' . rawurlencode($pnr), '⚠️', 'payrisk:' . $bid);
                }
            }
        } catch (Throwable $e) {
            // the score is a hint on the alert, never a reason to drop it
        }

        if (Settings::getBool('whatsapp_notify_admin', true) && $adminPhone !== '') {
            self::whatsapp($adminPhone, $text);
        }
        if ($adminEmail !== '') {
            self::email($adminEmail, 'Payment proof uploaded · ' . $pnr,
                self::wrapEmail('Payment proof uploaded', '<pre style="font-family:monospace;font-size:13px">' . e($text) . '</pre>'));
        }

        $phone = self::usablePhone($booking['contact_phone'] ?? '');
        if (Settings::getBool('whatsapp_notify_customer', true) && $phone !== '') {
            $company = Settings::getString('company_name', APP_NAME);
            self::whatsapp(
                $phone,
                "🚌 " . $company . "\n" . $pnr . " को भुक्तानी प्रमाण प्राप्त भयो ✅\n"
                . "जाँच भइरहेको छ — छिट्टै तपाईंको टिकट पक्का गर्नेछौं।",
                null,
                self::countryHint($booking),
                ['1' => $pnr, '2' => inr((float) ($booking['total_amount'] ?? 0))],
                $bid > 0 ? $bid : null,
                ['template_name' => 'shg_payment_received', 'purpose' => 'payment_received']
            );
        }
    }

    private static function staffBookingWhatsApp(string $phone, string $label, string $text, int $bid, string $purpose, ?string $hint = null, ?string $media = null): void
    {
        $meta = ['purpose' => $purpose];
        $vars = [];
        if ($media === null && Settings::getString('wa_cloud_tpl_message', '') === 'shg_office_alert') {
            $meta['template_name'] = 'shg_office_alert';
            $meta['template_lang'] = 'en';
            $vars = ['1' => $label, '2' => mb_substr(trim((string) preg_replace('/\s*\R\s*/u', ' · ', $text)), 0, 600)];
        }
        try {
            self::whatsapp($phone, $text, $media, $hint, $vars, $bid > 0 ? $bid : null, $meta);
        } catch (Throwable $e) {
            Logger::exception($e, 'whatsapp');
        }
    }

    /** WhatsApp the selling agent: their booking was approved + commission credited. */
    public static function agentBookingApproved(array $booking): void
    {
        if (!Settings::getBool('agent_notify_enabled', true)) {
            return;
        }
        $agent = self::agentFor($booking);
        if ($agent === null || $agent['phone'] === '') {
            return;
        }

        $pnr   = (string) ($booking['pnr'] ?? '');
        $facts = self::ticketFacts($booking);

        $commission = '';
        try {
            $amt = Database::scalar(
                "SELECT amount FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission' LIMIT 1",
                ['b' => (int) ($booking['id'] ?? 0)]
            );
            if ($amt !== null && (float) $amt > 0) {
                $commission = "कमिसन: " . inr((float) $amt) . " जम्मा भयो ✅\n";
            }
        } catch (Throwable $ignored) {
        }

        $text = "✅ बुकिङ " . $pnr . " स्वीकृत भयो\n"
              . ($facts['route'] !== '' ? "बाटो: " . $facts['route'] . "\n" : '')
              . ($facts['date'] !== ''  ? "मिति: " . $facts['date'] . "\n" : '')
              . ($facts['seats'] !== '' ? "सिट: " . $facts['seats'] . "\n" : '')
              . $commission
              . "— " . ($agent['code'] !== '' ? $agent['code'] . ' · ' : '') . Settings::getString('company_name', APP_NAME);
        /* 19 Nov 2026 (owner: "agent ko name ma kate pachi agent ra customer dubai lai ticket jaos"):
           the agent's message carries the ticket picture itself, so the agent can forward it.
           wa_agent_ticket_copy_on = 0 gives the words-only message back. Never when the agent's
           number is the customer's own (that phone already gets the ticket). */
        $media = null;
        if ($pnr !== '' && Settings::getBool('wa_agent_ticket_copy_on', true)) {
            $own = substr(preg_replace('/\D/', '', (string) ($booking['contact_phone'] ?? '')) ?? '', -10);
            if ($own === '' || $own !== substr(preg_replace('/\D/', '', (string) $agent['phone']) ?? '', -10)) {
                try {
                    $media = Ticket::imageUrl($pnr);
                } catch (Throwable $ignored) {
                    $media = null;
                }
            }
        }
        self::staffBookingWhatsApp($agent['phone'], 'Agent booking approved', $text,
            (int) ($booking['id'] ?? 0), 'booking_agent_approved', $agent['hint'] ?? null, $media);
    }

    /** WhatsApp the selling agent: booking rejected, customer asked to re-upload. */
    public static function agentBookingRejected(array $booking, string $reason = ''): void
    {
        if (!Settings::getBool('agent_notify_enabled', true)) {
            return;
        }
        $agent = self::agentFor($booking);
        if ($agent === null || $agent['phone'] === '') {
            return;
        }

        $text = "❌ बुकिङ " . (string) ($booking['pnr'] ?? '') . " अस्वीकृत भयो\n"
              . ($reason !== '' ? "कारण: " . $reason . "\n" : '')
              . "ग्राहकलाई भुक्तानी प्रमाण फेरि पठाउन भनिएको छ।";
        self::whatsapp($agent['phone'], $text, null, $agent['hint'] ?? null);
    }

    /** WhatsApp the selling agent: booking cancelled, commission reversed. */
    public static function agentBookingCancelled(array $booking): void
    {
        if (!Settings::getBool('agent_notify_enabled', true)) {
            return;
        }
        $agent = self::agentFor($booking);
        if ($agent === null || $agent['phone'] === '') {
            return;
        }

        $reversed = '';
        try {
            $amt = Database::scalar(
                "SELECT amount FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission_void' LIMIT 1",
                ['b' => (int) ($booking['id'] ?? 0)]
            );
            if ($amt !== null && (float) $amt < 0) {
                $reversed = "कमिसन " . inr(abs((float) $amt)) . " फिर्ता भयो।\n";
            }
        } catch (Throwable $ignored) {
        }

        $text = "🚫 बुकिङ " . (string) ($booking['pnr'] ?? '') . " रद्द भयो\n" . $reversed;
        self::whatsapp($agent['phone'], $text, null, $agent['hint'] ?? null);
    }

    /**
     * COD cash was settled at the counter — the ticket now reads PAID.
     * Tells the customer (fresh ticket link) and the selling agent.
     */
    public static function codSettled(array $booking): void
    {
        if (!Settings::getBool('notify_cod_settled', true)) {
            return;
        }

        $company = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr     = (string) ($booking['pnr'] ?? '');
        $amount  = inr((float) ($booking['total_amount'] ?? 0));
        $phone   = self::usablePhone($booking['contact_phone'] ?? '');

        if (Settings::getBool('whatsapp_notify_customer', true) && $phone !== '') {
            $text = "🚌 " . $company . "\n"
                  . $pnr . " को भुक्तानी प्राप्त भयो ✅\n"
                  . "जम्मा: " . self::waAmount($booking) . "\n"
                  . "तपाईंको टिकटमा अब PAID देखिन्छ — नयाँ प्रति डाउनलोड गर्नुहोस्:\n"
                  . Ticket::imageUrl($pnr);
            self::whatsapp($phone, $text, null, self::countryHint($booking));
        }

        if (Settings::getBool('agent_notify_enabled', true)) {
            $agent = self::agentFor($booking);
            if ($agent !== null && $agent['phone'] !== '') {
                self::whatsapp(
                    $agent['phone'],
                    "💵 " . $pnr . " को नगद भुक्तानी भयो (" . $amount . ")।\n"
                    . "टिकट PAID मा अपडेट भयो।"
                );
            }
        }
    }

    /** Welcome message when an agent account is created in Staff. */
    public static function agentWelcome(int $adminId, string $name, string $phone): void
    {
        if (!Settings::getBool('agent_notify_enabled', true)) {
            return;
        }
        $phone = self::usablePhone($phone);
        if ($adminId <= 0 || $phone === '') {
            return;
        }

        $code = '';
        try {
            require_once __DIR__ . '/agentwallet.php';
            $code = AgentWallet::agentCodeLabel($adminId);
        } catch (Throwable $ignored) {
        }

        $company = Settings::getString('company_name', APP_NAME);
        $text = "🙏 " . $company . " मा स्वागत छ" . ($name !== '' ? ", " . $name : '') . "!\n"
              . ($code !== '' ? "तपाईंको एजेन्ट कोड: " . $code . "\n" : "तपाईंको एजेन्ट कोड अफिसले दिनेछ।\n")
              . (Auth::oneDoorOn()
                  // 31 Oct 2026 (one door): every staff member and agent signs in on admin/login.php
                  ? implode("\n", self::oneDoorSignInLines())
                  : "लगइन (एजेन्ट पोर्टल): " . appUrl('admin/login.php?portal=agent') . "\n"
                    . "अफिसले दिएको इमेल, युजरनेम र पासवर्डले साइन इन गर्नुहोस्।");
        self::whatsapp($phone, $text);
    }

    /**
     * 31 Oct 2026 (one door): how a member of staff or an agent signs in now - ONE page,
     * admin/login.php, for agents, counters, staff and the office alike: "mobile number or ID",
     * then WhatsApp "hi" (then YES) or the 6-digit WhatsApp code, or the password. One mobile
     * may carry 2-3 IDs; each ID's own password opens that ID. Everyone lands on admin/home.php.
     * Short Nepali + English lines for agentWelcome / agentCredentials. Nothing here reads as
     * "password: …" or "code: 123456", so WaSend never mistakes the welcome for a secret.
     *
     * @return list<string>
     */
    public static function oneDoorSignInLines(bool $withPassword = false, bool $waDoor = true): array
    {
        /* 31 Oct 2026 (review): WhatsApp proof opens only Auth::OTP_DOOR_ROLES accounts (agent, counter,
           scanner). A staff sign-in with no such account opens with the password only - say only that. */
        if (!$waDoor) {
            $lines = [
                '🔐 लगइन · Sign in: ' . appUrl('admin/login.php'),
                'मोबाइल नम्बर वा ID लेख्नुहोस्, अनि पासवर्ड।',
                'Type your mobile number or ID, then your password.',
            ];
            if ($withPassword) {
                $lines[] = 'एउटै मोबाइलमा २-३ ID भए, जुन ID को पासवर्ड हाल्नुहुन्छ त्यही ID खुल्छ।';
                $lines[] = 'One mobile can hold 2-3 IDs: each ID opens with its own password.';
            }
            return $lines;
        }
        $hi = false;
        try {
            require_once __DIR__ . '/waverify.php';
            $hi = Settings::getBool('login_one_door_hi_on', true) && WaVerify::ready();
        } catch (Throwable $ignored) {
        }
        $lines = [
            '🔐 लगइन · Sign in: ' . appUrl('admin/login.php'),
            $hi
                ? 'मोबाइल नम्बर वा ID लेख्नुहोस्, अनि WhatsApp मा "hi" पठाउनुहोस् (त्यसपछि YES), वा ६ अङ्कको WhatsApp कोड, वा पासवर्ड।'
                : 'मोबाइल नम्बर वा ID लेख्नुहोस्, अनि ६ अङ्कको WhatsApp कोड वा पासवर्ड।',
            $hi
                ? 'Type your mobile number or ID, then send "hi" on WhatsApp (then YES), or use the 6-digit WhatsApp code, or your password.'
                : 'Type your mobile number or ID, then use the 6-digit WhatsApp code or your password.',
        ];
        if ($withPassword) {
            $lines[] = 'एउटै मोबाइलमा २-३ ID भए, जुन ID को पासवर्ड हाल्नुहुन्छ त्यही ID खुल्छ।';
            $lines[] = 'One mobile can hold 2-3 IDs: each ID opens with its own password.';
        }
        return $lines;
    }

    /**
     * 23 Oct 2026 (owner: "admin approve paxi ID password WhatsApp ma aaune"): the sign-in details after an
     * approval - agent code, username (the mobile), the first password and the portal link - in ONE message.
     * The password is a one-time one (must_change_pw): the person replaces it at the first sign-in.
     *
     * @return bool|string true when an API delivered it; a wa.me link (the office taps it) when no sender
     *                     could - the caller shows that link, so the message still reaches the person.
     */
    public static function agentCredentials(int $adminId, string $name, string $phone, string $username, string $password, string $kind = 'agent'): bool|string
    {
        $phone = self::usablePhone($phone);
        if ($phone === '' || $password === '' || $username === '') {
            return false;
        }
        $code = '';
        if ($adminId > 0) {   // staff (no selling account) have no agent code
            try {
                require_once __DIR__ . '/agentwallet.php';
                $code = AgentWallet::agentCodeLabel($adminId);
            } catch (Throwable $ignored) {
            }
        }
        $company = Settings::getString('company_name', APP_NAME);
        $who     = $kind === 'partner' ? 'Partner' : ($kind === 'staff' ? 'Staff' : 'Agent');
        /* 31 Oct 2026 (one door): the sign-in page is admin/login.php for everybody - "mobile number or ID",
           then WhatsApp hi / code or this password. The old /team/ page stays only while the switch is off.
           "🔑 Password: …" keeps its shape: WaSend / MsgLedger mask exactly that in every log. */
        $oneDoor = Auth::oneDoorOn();
        /* 31 Oct 2026 (review): a staff sign-in opens with WhatsApp hi / code only when this mobile also
           carries a member account (e.g. the "counter login" tick); otherwise it is the password only. */
        $waDoor = true;
        if ($oneDoor && $kind === 'staff') {
            try {
                $waDoor = Auth::otpDoorAccounts($phone) !== [];
            } catch (Throwable $ignored) {
                $waDoor = false;
            }
        }
        $text = "🙏 " . $company . " मा स्वागत छ" . ($name !== '' ? ", " . $name : '') . "!\n"
              . "तपाईंको " . $who . " खाता स्वीकृत भयो · Your " . strtolower($who) . " account is approved ✅\n\n"
              . ($code !== '' ? "🆔 " . $who . " code: " . $code . "\n" : '')
              . ($oneDoor ? "👤 मोबाइल वा ID · Mobile or ID: " : "👤 Username: ") . $username . "\n"
              . "🔑 Password: " . $password . "\n"
              . ($oneDoor
                  ? implode("\n", self::oneDoorSignInLines(true, $waDoor)) . "\n\n"
                  : "🔗 Login: " . appUrl('team/') . "\n\n")
              . "पहिलो लगइनमा नयाँ पासवर्ड राख्नुहोस्। Face ID / फिंगरप्रिन्ट पनि थप्न सकिन्छ।\n"
              . "Change the password at your first sign-in. You can add Face ID / fingerprint there too.\n"
              . "🔒 यो पासवर्ड कसैलाई नदिनुहोस् · Never share this password.";
        return self::whatsapp($phone, $text, null, null, [], null, ['purpose' => 'team_credentials', 'admin_id' => $adminId]);
    }

    /** Broadcast one message to every active agent (schedule changes etc.). */
    public static function agentScheduleAlert(string $message): int
    {
        if (!Settings::getBool('agent_notify_enabled', true) || trim($message) === '') {
            return 0;
        }

        $sent = 0;
        try {
            $agents = Database::fetchAll(
                "SELECT id, phone FROM admins WHERE role = 'agent' AND is_active = 1 AND COALESCE(phone,'') <> ''"
            );
            foreach ($agents as $a) {
                $phone = self::usablePhone($a['phone']);
                if ($phone === '') {
                    continue;
                }
                if (self::whatsapp($phone, "📢 " . Settings::getString('company_name', APP_NAME) . "\n" . trim($message)) === true) {
                    $sent++;
                }
            }
        } catch (Throwable $e) {
            Logger::error('agentScheduleAlert failed: ' . $e->getMessage(), [], 'automation');
        }
        return $sent;
    }

    /**
     * One agent's end-of-day summary (cron/daily-summary.php).
     *
     * @param array{id: int, name: string, phone: string, email: string, code: string} $agent
     * @param array{bookings: int, pax: int, commission: float, cash: float,
     *              balance_commission: float, balance_cash: float} $stats
     */
    public static function agentDailySummary(array $agent, array $stats): void
    {
        $company = Settings::getString('company_name', APP_NAME);
        $line = "📊 " . $company . " · Daily summary\n"
              . "Bookings today: " . (int) $stats['bookings'] . " (" . (int) $stats['pax'] . " pax)\n"
              . "Commission earned: " . inr((float) $stats['commission']) . "\n"
              . "Cash collected: " . inr((float) $stats['cash']) . "\n"
              . "Wallet — commission: " . inr((float) $stats['balance_commission'])
              . " · cash due: " . inr((float) $stats['balance_cash']);

        $phone = self::usablePhone($agent['phone'] ?? '');
        if ($phone !== '') {
            self::whatsapp($phone, $line);
        }

        if (!empty($agent['email'])) {
            $html = self::wrapEmail(
                'Your daily summary',
                '<p>Namaste' . (!empty($agent['name']) ? ' ' . e($agent['name']) : '') . ',</p>'
                . '<table cellpadding="6" style="border-collapse:collapse;font-size:14px">'
                . '<tr><td>Bookings today</td><td><strong>' . (int) $stats['bookings'] . '</strong> (' . (int) $stats['pax'] . ' pax)</td></tr>'
                . '<tr><td>Commission earned</td><td><strong>' . e(inr((float) $stats['commission'])) . '</strong></td></tr>'
                . '<tr><td>Cash collected</td><td><strong>' . e(inr((float) $stats['cash'])) . '</strong></td></tr>'
                . '<tr><td>Wallet commission balance</td><td>' . e(inr((float) $stats['balance_commission'])) . '</td></tr>'
                . '<tr><td>Cash due to company</td><td>' . e(inr((float) $stats['balance_cash'])) . '</td></tr>'
                . '</table>'
            );
            self::email((string) $agent['email'], 'Daily summary · ' . date('d M Y'), $html);
        }
    }

    /**
     * Admin end-of-day revenue digest (cron/daily-summary.php).
     *
     * @param array{date: string, bookings: int, pax: int, revenue: float,
     *              pending: int, routes: list<string>, agents: list<string>} $stats
     */
    public static function adminDailyDigest(array $stats): void
    {
        $adminPhone = Settings::getString('admin_whatsapp', Settings::officePhone());
        $adminEmail = Settings::getString('admin_email', Settings::getString('company_email', ''));

        $short = "📈 Today (" . $stats['date'] . ")\n"
               . "Bookings: " . (int) $stats['bookings'] . " (" . (int) $stats['pax'] . " pax)\n"
               . "Revenue: " . inr((float) $stats['revenue']) . "\n"
               . "Pending approvals: " . (int) $stats['pending'];
        // 29 Oct 2026: the day's insights (daily-summary.php), one line each.
        $insights = array_values(array_filter((array) ($stats['insights'] ?? []), 'is_string'));
        if ($insights !== []) {
            $short .= "\n" . implode("\n", $insights);
        }

        if (Settings::getBool('whatsapp_notify_admin', true) && $adminPhone !== '') {
            self::whatsapp($adminPhone, $short);
        }

        if ($adminEmail !== '') {
            $routeRows = '';
            foreach ($stats['routes'] as $r) {
                $routeRows .= '<li>' . e($r) . '</li>';
            }
            $agentRows = '';
            foreach ($stats['agents'] as $a) {
                $agentRows .= '<li>' . e($a) . '</li>';
            }
            $html = self::wrapEmail(
                'Daily digest · ' . $stats['date'],
                '<p><strong>' . (int) $stats['bookings'] . '</strong> bookings · <strong>' . (int) $stats['pax'] . '</strong> passengers · '
                . '<strong>' . e(inr((float) $stats['revenue'])) . '</strong> revenue</p>'
                . '<p>Pending approvals: <strong>' . (int) $stats['pending'] . '</strong></p>'
                . ($routeRows !== '' ? '<p><strong>By route</strong></p><ul>' . $routeRows . '</ul>' : '')
                . ($agentRows !== '' ? '<p><strong>Top agents</strong></p><ul>' . $agentRows . '</ul>' : '')
                . ($insights !== [] ? '<p><strong>Insights</strong></p><ul><li>' . implode('</li><li>', array_map('e', $insights)) . '</li></ul>' : '')
            );
            self::email($adminEmail, 'Daily digest · ' . $stats['date'], $html);
        }
    }

    /**
     * Can an admin WhatsApp alert actually be delivered right now? The
     * exactly-once crons (alerts.php) MUST check this BEFORE they claim a
     * dedupe key — a claim taken while admin WhatsApp is off or unconfigured
     * would burn the one-per-schedule/booking alert forever. Kept here so the
     * gate can never drift from the one inside lowSeatAlert/pendingApprovalAlert.
     */
    public static function adminWhatsappReady(): bool
    {
        return Settings::getBool('whatsapp_notify_admin', true)
            && Settings::getString('admin_whatsapp', Settings::officePhone()) !== '';
    }

    /** Low remaining-seat warning to admin (cron/alerts.php, pre-claimed). */
    public static function lowSeatAlert(array $d): void
    {
        $adminPhone = Settings::getString('admin_whatsapp', Settings::officePhone());
        if (!Settings::getBool('whatsapp_notify_admin', true) || $adminPhone === '') {
            return;
        }
        self::whatsapp(
            $adminPhone,
            "⚠️ Only " . (int) ($d['remaining'] ?? 0) . " seats left for "
            . (string) ($d['date'] ?? '') . " · " . (string) ($d['route'] ?? '') . "\n"
            . "Board: " . appUrl('admin/seatmap.php')
        );
    }

    /** Unreviewed payment proofs waiting too long (cron/alerts.php, pre-claimed). */
    public static function pendingApprovalAlert(array $items): void
    {
        $adminPhone = Settings::getString('admin_whatsapp', Settings::officePhone());
        if (!Settings::getBool('whatsapp_notify_admin', true) || $adminPhone === '' || $items === []) {
            return;
        }
        $lines = ["⏰ Payment proofs waiting for review:"];
        foreach (array_slice($items, 0, 5) as $it) {
            $lines[] = "• " . (string) ($it['pnr'] ?? '') . " · " . inr((float) ($it['amount'] ?? 0))
                     . " · " . (int) ($it['minutes'] ?? 0) . " min";
        }
        if (count($items) > 5) {
            $lines[] = "…and " . (count($items) - 5) . " more.";
        }
        $lines[] = "Review: " . appUrl('admin/payments.php');
        self::whatsapp($adminPhone, implode("\n", $lines));
    }

    /**
     * Admin "send test email" diagnostic (mirrors whatsappTest/smsTest).
     *
     * @return array{ok: bool, stage: string, detail: string}
     */
    public static function emailTest(string $to): array
    {
        $to = Security::email($to);
        if ($to === '') {
            return ['ok' => false, 'stage' => 'input', 'detail' => 'That does not look like an email address.'];
        }
        if (!Settings::getBool('email_enabled', true)) {
            return ['ok' => false, 'stage' => 'config', 'detail' => 'Email is switched off (email_enabled) in Automation settings.'];
        }
        if (Settings::getString('smtp_host', '') === '') {
            return ['ok' => false, 'stage' => 'config', 'detail' => 'No SMTP host configured — set smtp_host (e.g. smtp.gmail.com), smtp_user and a Gmail App Password in Notify settings. Without SMTP, PHP mail() is used, which most servers cannot deliver from.'];
        }

        $ok = self::email(
            $to,
            'Test email · ' . Settings::getString('company_name', APP_NAME),
            self::wrapEmail('SMTP test ✅', '<p>If you can read this, outgoing email works.</p><p>Sent ' . e(date('d M Y H:i:s')) . '</p>')
        );

        return $ok
            ? ['ok' => true, 'stage' => 'sent', 'detail' => 'Test email sent to ' . $to . ' — check the inbox (and spam).']
            : ['ok' => false, 'stage' => 'send', 'detail' => 'SMTP send failed — for Gmail use smtp.gmail.com : 587 : tls with a 16-character App Password (not the account password). Details in Admin → Activity/Logs (mail channel).'];
    }

    /* =================================================================
     *  Trip lifecycle — automatic reminders and journey updates
     *
     *  V6 asks for these to fire with no admin action:
     *    12 hours before departure · 2 hours before departure ·
     *    bus started · reached border · arrived.
     *
     *  The 12h/2h reminders are driven by cron/reminders.php; the three
     *  journey events are driven by one click on Admin -> Trips. Both go
     *  through tripEvent() so the wording, the channel choice and the
     *  message log stay identical whichever path fired them.
     * ================================================================= */

    /** The lifecycle events, in the order a journey goes through them. */
    // 'cancelled' (8 Oct 2026, D7-01): TripNotify::notifyCancellation() always
    // sent it, and this list refused it as "Unknown trip event." — so a trip
    // the office cancelled reached no passenger at all.
    // 'reminder_24h' (16 Nov 2026, P8-4b): its own switch, off by default.
    public const TRIP_EVENTS = ['reminder_24h', 'reminder_12h', 'reminder_2h', 'delayed', 'cancelled', 'departed', 'border', 'arrived', 'bus_near'];

    /**
     * Is this lifecycle event switched on? Callers check this BEFORE they
     * claim a row in trip_events — a claim made while the channel is off
     * would permanently suppress the message once it is switched back on.
     */
    public static function tripEventEnabled(string $event): bool
    {
        if (!Settings::getBool('trip_reminders_enabled', true)) {
            return false;
        }

        return match ($event) {
            // 16 Nov 2026 (P8-4b): one more customer message a trip - the owner switches it on.
            'reminder_24h' => Settings::getBool('reminder_24h_enabled', false),
            'reminder_12h' => Settings::getBool('reminder_12h_enabled', true),
            'reminder_2h'  => Settings::getBool('reminder_2h_enabled', true),
            'departed', 'border', 'arrived' => Settings::getBool('trip_status_notify', true),
            // 19 Sep 2026: GPS says the coach is ~30 min from the passenger's own
            // pickup (includes/etaalerts.php). Its own switch, off by default.
            'bus_near'     => Settings::getBool('eta_alert_on', false),
            default        => false,
        };
    }

    /**
     * Send one lifecycle message for one booking, over WhatsApp and SMS.
     *
     * $ctx lets a caller that has already joined the leg (the cron, the
     * admin fan-out) pass route / date / time / seats straight through
     * instead of paying for two more queries per passenger. Anything
     * missing is filled in from ticketFacts().
     *
     * @param array<string, mixed> $booking bookings row (needs id, pnr, contact_phone)
     * @param array<string, mixed> $ctx     route|date|depTime|seats|boarding
     * @return array{ok: bool, channels: string, detail: string}
     */
    public static function tripEvent(array $booking, string $event, array $ctx = []): array
    {
        if (!in_array($event, self::TRIP_EVENTS, true)) {
            return ['ok' => false, 'channels' => '', 'detail' => 'Unknown trip event.'];
        }

        // usablePhone(), not just === '': counter sales store the placeholder
        // '0000000000', which would otherwise be sent five lifecycle messages
        // (intlDigits turns it into +91 0000000000 for a real Twilio attempt).
        $phone = self::usablePhone($booking['contact_phone'] ?? '');
        if ($phone === '') {
            return ['ok' => false, 'channels' => '', 'detail' => 'Booking has no usable contact number.'];
        }

        // Drop blank context keys first: array-union (+=) never overwrites an
        // existing key, so an empty 'route' in $ctx would otherwise mask the
        // real one that ticketFacts() can look up.
        $facts = array_filter(
            array_map(static fn($v): string => trim((string) $v), $ctx),
            static fn(string $v): bool => $v !== ''
        );
        if (($facts['route'] ?? '') === '' || ($facts['seats'] ?? '') === '') {
            $facts += self::ticketFacts($booking);
        }
        $facts += ['route' => '', 'date' => '', 'depTime' => '', 'seats' => '', 'boarding' => ''];

        $company = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr     = (string) ($booking['pnr'] ?? '');
        $hint    = self::countryHint($booking);
        $bid     = (int) ($booking['id'] ?? 0);

        $body = self::tripEventBody($event, $company, $pnr, $facts);

        $channels = [];
        $ok       = false;

        if (Settings::getBool('whatsapp_notify_customer', true)) {
            /* 5 Oct 2026 — the same update on AiSensy's approved template
               while aisensy_mode is "always" (Meta refuses templates, so the
               plain line below reaches only a passenger who wrote in the last
               24 h). Never allowed to break the event. */
            $aisSent = false;
            try {
                if (!class_exists('AiSensyAPI') && is_file(ROOT_PATH . '/whatsapp/aisensy.php')) {
                    require_once ROOT_PATH . '/whatsapp/aisensy.php';
                }
                if (class_exists('AiSensyAPI')) {
                    [$aisHead, $aisDetail] = self::tripEventLine($event, $facts);
                    $ais = AiSensyAPI::tripUpdate($booking, $event, $aisHead, $aisDetail, $body['whatsapp']);
                    if ($ais['ok']) {
                        $channels[] = 'ais';
                        $ok = true;
                        $aisSent = true;
                    }
                }
            } catch (Throwable $e) {
                Logger::warning('AiSensy trip update failed', ['pnr' => $pnr, 'event' => $event, 'err' => $e->getMessage()]);
            }

            // On the AiSensy driver this would be a second copy of the same update.
            if (!$aisSent || Settings::getString('whatsapp_driver', '') !== 'aisensy') {
                /* 19 Nov 2026 (WA-2): outside the 24 h window a reminder / "bus
                   on the way" goes on its own APPROVED template
                   (shg_trip_reminder, shg_bus_live); until then nothing changes. */
                $tripMeta = [];
                try {
                    require_once __DIR__ . '/watplmeta.php';
                    $tt = self::tripTemplate($booking, $event, $facts, $pnr);
                    if ($tt !== null) {
                        $tripMeta = ['meta_tpl' => $tt, 'purpose' => $event];
                    }
                } catch (Throwable $ignored) {
                    $tripMeta = [];
                }
                $wa = self::whatsapp($phone, $body['whatsapp'], null, $hint, [], $tripMeta !== [] && $bid > 0 ? $bid : null, $tripMeta);
                if ($wa === true) {
                    $channels[] = 'wa';
                    $ok = true;
                }
                // A string return is the click-to-chat fallback (no driver
                // configured) — already logged by whatsapp(); not a delivery.
            }
        }

        if (Settings::getBool('sms_notify_customer', true)) {
            if (self::sms($phone, $body['sms'], $hint, $bid > 0 ? $bid : null)) {
                $channels[] = 'sms';
                $ok = true;
            }
        }

        /* Web Push (13 Sep 2026): the installed app's own channel — free,
           instant, and independent of the WhatsApp sender (63112). Counted
           as a channel when at least one phone accepted it; never blocks
           or throws — a push failure must not turn a sent WhatsApp into a
           "failed" event row. */
        try {
            if (!class_exists('WebPush')) {
                require_once __DIR__ . '/webpush.php';
            }
            if ($bid > 0 && WebPush::enabled()) {
                $push = WebPush::sendToBooking($bid, WebPush::tripEventPayload($event, $pnr, $facts, $company), $event);
                if ($push['sent'] > 0) {
                    $channels[] = 'push';
                    $ok = true;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('WebPush trip event failed', ['pnr' => $pnr, 'event' => $event, 'err' => $e->getMessage()]);
        }

        return [
            'ok'       => $ok,
            'channels' => implode(',', $channels),
            'detail'   => $ok
                ? 'Sent via ' . implode(' + ', $channels)
                : 'No channel delivered it — check Settings -> Test WhatsApp / Test SMS.',
        ];
    }

    /**
     * The registry template for a trip event (19 Nov 2026, WA-2), or null
     * while it is not APPROVED: reminder_24h / 12h / 2h -> shg_trip_reminder
     * (name, route, date, time, boarding point); departed / bus_near ->
     * shg_bus_live (name, route + the live track link as its URL button).
     * Values come from the booking; a missing one is sent as '-'.
     *
     * @param array<string,string> $facts
     */
    private static function tripTemplate(array $booking, string $event, array $facts, string $pnr): ?array
    {
        $purpose = str_starts_with($event, 'reminder_') ? 'reminder' : (in_array($event, ['departed', 'bus_near'], true) ? 'bus_live' : '');
        if ($purpose === '') {
            return null;
        }
        $name = '';
        if ((int) ($booking['id'] ?? 0) > 0) {
            $name = trim((string) Database::scalar(
                'SELECT full_name FROM booking_passengers WHERE booking_id = :id ORDER BY id LIMIT 1',
                ['id' => (int) $booking['id']], ''
            ));
        }
        $time = '';
        foreach ([(string) ($facts['boardingTime'] ?? ''), (string) ($facts['depTime'] ?? '')] as $cand) {
            $ts = $cand !== '' ? strtotime($cand) : false;
            if ($ts !== false) {
                $time = date('g:i A', $ts);
                break;
            }
        }
        $board = (string) ($facts['boarding'] ?? '') !== '' ? (string) $facts['boarding'] : (string) ($facts['boardingStop'] ?? '');
        $board = trim((string) preg_replace('/\s*@\s*[0-2]?\d:\d{2}\s*$/u', '', (string) preg_replace('/\s*\[[^\]]*\]\s*/u', ' ', $board)));
        $route = str_replace(' → ', ' to ', (string) ($facts['route'] ?? ''));
        $ctx = [
            'name'     => $name,
            'route'    => $route,
            'date'     => ($facts['date'] ?? '') !== '' && Security::isValidDate((string) $facts['date']) ? formatDate((string) $facts['date'], 'j M Y') : (string) ($facts['date'] ?? ''),
            'time'     => $time,
            'boarding' => $board,
        ];
        if ($purpose === 'bus_live' && $pnr !== '' && class_exists('Ticket')) {
            $track = Ticket::trackUrl($pnr);
            $base  = rtrim(appUrl(''), '/') . '/';
            $ctx['track_path'] = str_starts_with($track, $base) ? substr($track, strlen($base)) : '';
        }
        return WaTplMeta::forPurpose($purpose, $ctx);
    }

    /**
     * One-line form of a bus update for a template variable (no newlines):
     * [what happened, the trip it is about].
     *
     * @param array<string,string> $f
     * @return array{0: string, 1: string}
     */
    private static function tripEventLine(string $event, array $f): array
    {
        $head = match ($event) {
            'reminder_24h' => 'Your trip is about 24 hours away. Keep your ticket and a photo ID ready',
            'reminder_12h' => 'Your bus leaves in about 12 hours. Carry a photo ID for the border',
            'reminder_2h'  => 'Your bus leaves in about 2 hours. Please reach the boarding point on time',
            'delayed'      => 'Your bus is delayed' . (!empty($f['delayMinutes']) ? ' by about ' . (int) $f['delayMinutes'] . ' minutes' : '')
                              . (!empty($f['delayNote']) ? ' (' . mb_substr((string) $f['delayNote'], 0, 80) . ')' : ''),
            'cancelled'    => 'Your trip on this date is cancelled. The office will contact you about your ticket'
                              . (!empty($f['cancelReason']) ? ' (' . mb_substr((string) $f['cancelReason'], 0, 80) . ')' : ''),
            'departed'     => 'Your bus has started its journey',
            'border'       => 'Your bus has reached the border. Keep your photo ID ready',
            'arrived'      => 'Your bus has arrived. Thank you for travelling with us',
            'bus_near'     => 'Your bus is about ' . (string) ($f['etaMin'] ?? '30') . ' minutes from your boarding point. Please be ready',
            default        => 'Bus update',
        };
        $parts = [];
        if (($f['route'] ?? '') !== '') {
            $parts[] = str_replace('→', 'to', (string) $f['route']);
        }
        $when = trim(($f['date'] ?? '') . (($f['depTime'] ?? '') !== '' ? ' ' . $f['depTime'] : ''));
        if ($when !== '') {
            $parts[] = $when;
        }
        if (($f['seats'] ?? '') !== '') {
            $parts[] = 'seat ' . $f['seats'];
        }
        if (($f['boarding'] ?? '') !== '') {
            $parts[] = 'boarding ' . trim(explode('@', (string) $f['boarding'])[0]);
        }
        return [$head, mb_substr(implode(', ', $parts), 0, 300)];
    }

    /**
     * The wording for each lifecycle event. Deliberately short, bilingual
     * (English + Nepali/Hindi) and free of jargon — most passengers on this
     * route read a phone screen slowly, so the first line must already say
     * what happened.
     *
     * @param array{route:string,date:string,depTime:string,seats:string,boarding:string} $f
     * @return array{whatsapp: string, sms: string}
     */
    private static function tripEventBody(string $event, string $company, string $pnr, array $f): array
    {
        $when     = trim($f['date'] . ($f['depTime'] !== '' ? ' · ' . $f['depTime'] : ''));
        $seatLine = $f['seats'] !== '' ? 'Seat: ' . $f['seats'] . "\n" : '';
        $routeLn  = $f['route'] !== '' ? 'Route: ' . $f['route'] . "\n" : '';
        $boardLn  = $f['boarding'] !== '' ? 'Boarding: ' . $f['boarding'] . "\n" : '';
        $helpline = Settings::officePhone();
        $border   = Settings::getString('border_point_name', 'Rupaidiha ⇄ Jamunaha');
        $destCity = '';
        if ($f['route'] !== '' && str_contains($f['route'], '→')) {
            $destCity = trim((string) (explode('→', $f['route'])[1] ?? ''));
        }

        /* 8 Oct 2026 (D7-M1): date + time are the passenger's own PICKUP (the
           caller passes them), and the 12-hour reminder says "today" or
           "tomorrow" from that date — it went out at 1-3 AM on the travel day
           saying "tomorrow". A caller that does not know says neither. */
        $dayHead = match ((string) ($f['pickupToday'] ?? '')) {
            '1'     => 'Aaja yatra / आज यात्रा',
            '0'     => 'Yatra bholi / भोलि यात्रा',
            default => 'Yatra reminder / यात्रा सम्झना',
        };

        return match ($event) {
            /* 16 Nov 2026 (P8-4b): the day-before reminder, Nepali first - the
               passenger's own pickup time and stop, the seat and the ticket
               link (the same signed picture link the ticket message carries). */
            'reminder_24h' => [
                'whatsapp' => "🚌 " . $company . "\n"
                    . match ((string) ($f['pickupToday'] ?? '')) {
                        '1'     => 'आज यात्रा · Trip today',
                        '0'     => 'भोलि यात्रा · Trip tomorrow',
                        default => 'यात्रा सम्झना · Trip reminder',
                    } . " — " . $pnr . "\n"
                    . ($f['route'] !== '' ? "रुट · Route: " . $f['route'] . "\n" : '')
                    . ($when !== '' ? "चढ्ने समय · Pickup: " . $when . "\n" : '')
                    . ($f['boarding'] !== '' ? "चढ्ने ठाउँ · Boarding: " . $f['boarding'] . "\n" : '')
                    . ($f['seats'] !== '' ? "सिट · Seat: " . $f['seats'] . "\n" : '')
                    . (($tl = self::tripTicketLink($pnr)) !== '' ? "टिकट · Ticket: " . $tl . "\n" : '')
                    . "\n📄 फोटो भएको परिचयपत्र साथमा ल्याउनुहोस् — बोर्डरमा चाहिन्छ।\n"
                    . "Carry a valid photo ID for the border crossing.\n"
                    . ($helpline !== '' ? "सहयोग · Help: " . $helpline : ''),
                'sms' => $company . ': Trip reminder ' . $pnr . '.'
                    . ($f['route'] !== '' ? ' ' . $f['route'] . '.' : '')
                    . ($when !== '' ? ' Pickup ' . $when . '.' : '')
                    . ($f['boarding'] !== '' ? ' At ' . trim(explode('@', (string) $f['boarding'])[0]) . '.' : '')
                    . ($f['seats'] !== '' ? ' Seat ' . $f['seats'] . '.' : '')
                    . ' Carry photo ID for the border.',
            ],
            'reminder_12h' => [
                'whatsapp' => "🚌 " . $company . "\n"
                    . $dayHead . " — booking " . $pnr . "\n"
                    . $routeLn . ($when !== '' ? "Pickup / चढ्ने समय: " . $when . "\n" : '') . $seatLine . $boardLn
                    . "\n📄 Photo ID sathai lyaunuhos — border ma chahincha.\n"
                    . "Carry a valid photo ID for the border crossing.\n"
                    . ($helpline !== '' ? "Help: " . $helpline : ''),
                'sms' => $company . ': Trip reminder ' . $pnr . '.'
                    . ($f['route'] !== '' ? ' ' . $f['route'] . '.' : '')
                    . ($when !== '' ? ' Pickup ' . $when . '.' : '')
                    . ($f['seats'] !== '' ? ' Seat ' . $f['seats'] . '.' : '')
                    . ' Carry photo ID for the border.',
            ],
            'cancelled' => [
                /* Messaging only (D7-01): the booking is not touched here and
                   NO refund is promised — the owner settles every one by hand. */
                'whatsapp' => "❌ " . $company . "\n"
                    . "यात्रा रद्द / Trip cancelled — booking " . $pnr . "\n"
                    . $routeLn . ($f['date'] !== '' ? "Date: " . $f['date'] . "\n" : '')
                    . (!empty($f['cancelReason']) ? "Reason: " . mb_substr((string) $f['cancelReason'], 0, 120) . "\n" : '')
                    . "\nकार्यालयले तपाईंको टिकटबारे सम्पर्क गर्नेछ।\n"
                    . "The office will contact you about your ticket.\n"
                    . ($helpline !== '' ? "Help: " . $helpline : ''),
                'sms' => $company . ': Trip cancelled. ' . $pnr . '.'
                    . ($f['route'] !== '' ? ' ' . $f['route'] . '.' : '')
                    . ($f['date'] !== '' ? ' ' . $f['date'] . '.' : '')
                    . ' The office will contact you about your ticket.'
                    . ($helpline !== '' ? ' Help: ' . $helpline : ''),
            ],
            'reminder_2h' => [
                'whatsapp' => "⏰ " . $company . "\n"
                    . "2 ghanta ma bus aaunchha / 2 घंटे में बस — booking " . $pnr . "\n"
                    . $routeLn . ($when !== '' ? "Pickup / चढ्ने समय: " . $when . "\n" : '') . $seatLine . $boardLn
                    /* 25 Nov 2026 (op5): the passenger's own pickup map + that place's phone +
                       the ticket picture (it carries the pickup QR) - TripNotify::reminderExtras() */
                    . (($f['pickupMap'] ?? '') !== '' ? "📍 चढ्ने ठाउँ · Pickup map: " . $f['pickupMap'] . "\n" : '')
                    . (($f['pickupPhone'] ?? '') !== '' ? "📞 त्यहाँको फोन · Place phone: " . $f['pickupPhone'] . "\n" : '')
                    . (($f['withTicket'] ?? '') === '1' && ($tl2 = self::tripTicketLink($pnr)) !== '' ? "🎫 टिकट (QR सहित) · Ticket: " . $tl2 . "\n" : '')
                    . "\n🎒 Boarding point ma samayamai pugnuhos.\n"
                    . "Please reach the boarding point on time.\n"
                    . ($helpline !== '' ? "Help: " . $helpline : ''),
                'sms' => $company . ': Your bus reaches your stop in about 2 hours. ' . $pnr . '.'
                    . ($when !== '' ? ' ' . $when . '.' : '')
                    . ($f['seats'] !== '' ? ' Seat ' . $f['seats'] . '.' : '')
                    . ' Please reach the boarding point on time.'
                    . (($f['pickupMap'] ?? '') !== '' ? ' Map: ' . $f['pickupMap'] : ''),
            ],
            'delayed' => [
                'whatsapp' => "⏳ " . $company . "\n"
                    . "Bus dhila bhayo / बस में देरी — " . $pnr . "\n"
                    . $routeLn . ($when !== '' ? "Planned pickup: " . $when . "\n" : '')
                    . (!empty($f['delayMinutes']) ? "Delay: ~" . $f['delayMinutes'] . " min\n" : '')
                    . (!empty($f['delayNote']) ? "Note: " . $f['delayNote'] . "\n" : '')
                    . "\nKripaya dhairya rakhnuhos. Updated time ma bus chhalchha.\n"
                    . "We apologise for the delay. The bus will depart at the updated time.\n"
                    . ($helpline !== '' ? "Help: " . $helpline : ''),
                'sms' => $company . ': Your bus is delayed. ' . $pnr . '.'
                    . (!empty($f['delayMinutes']) ? ' ~' . $f['delayMinutes'] . ' min delay.' : '')
                    . ' We apologise for the inconvenience.',
            ],
            'departed' => [
                'whatsapp' => "🚌 " . $company . "\n"
                    . "Bus hindyo / बस चल पड़ी — " . $pnr . "\n"
                    . $routeLn . $seatLine
                    . "\nYour bus has started its journey. Safe travels 🙏",
                'sms' => $company . ': Your bus has started. ' . $pnr . '.'
                    . ($f['route'] !== '' ? ' ' . $f['route'] . '.' : '') . ' Safe journey.',
            ],
            'border' => [
                'whatsapp' => "🛂 " . $company . "\n"
                    . "Bus border pugyo / बस बॉर्डर पहुँची — " . $pnr . "\n"
                    . "Border: " . $border . "\n"
                    . "\n📄 Aafno photo ID tayar rakhnuhos.\n"
                    . "Please keep your photo ID ready for the crossing.",
                'sms' => $company . ': Your bus has reached the border (' . $border . '). '
                    . $pnr . '. Keep your photo ID ready.',
            ],
            'arrived' => [
                'whatsapp' => "✅ " . $company . "\n"
                    . "Bus pugyo / बस पहुँच गई — " . $pnr . "\n"
                    . ($destCity !== '' ? "Arrived at: " . $destCity . "\n" : '')
                    . "\nThank you for travelling with us 🙏\n"
                    . "Feriparne ma feri bhetaula.",
                'sms' => $company . ': Your bus has arrived'
                    . ($destCity !== '' ? ' at ' . $destCity : '') . '. ' . $pnr
                    . '. Thank you for travelling with us.',
            ],
            'bus_near' => [
                'whatsapp' => "🚌 " . $company . "
"
                    . "बस नजिकै आइपुग्यो — " . $pnr . "
"
                    . ($f['boarding'] !== '' ? "तपाईंको चढ्ने ठाउँ: " . $f['boarding'] . "
" : '')
                    . "बस करिब " . (string) ($f['etaMin'] ?? '30') . " मिनेटमा आइपुग्छ। कृपया तयार भएर बस्नुहोस्।
"
                    . ($f['seats'] !== '' ? "सिट: " . $f['seats'] . "
" : '')
                    . ($helpline !== '' ? "सहयोग: " . $helpline : ''),
                'sms' => $company . ': Bus is about ' . (string) ($f['etaMin'] ?? '30') . ' min from '
                    . ($f['boarding'] !== '' ? $f['boarding'] : 'your stop') . '. Please be ready. ' . $pnr,
            ],
            default => ['whatsapp' => '', 'sms' => ''],
        };
    }

    /** The signed ticket-picture link for a reminder ('' when it cannot be built - the reminder still goes). */
    private static function tripTicketLink(string $pnr): string
    {
        if ($pnr === '' || !class_exists('Ticket')) {
            return '';
        }
        try {
            return Ticket::imageUrl($pnr);
        } catch (Throwable $e) {
            return '';
        }
    }


    /* =================================================================
     *  Refund desk
     * ================================================================= */

    /**
     * A refund was approved by the accounts desk — tell the customer how
     * much is coming back and against which reference.
     */
    public static function refundProcessed(array $booking, float $amount, string $ref = ''): void
    {
        if (!Settings::getBool('refund_notify_customer', true)) {
            return;
        }

        $company = (string) Settings::companyFor((string) ($booking['counter_code'] ?? ''), (string) ($booking['entity'] ?? ''))['name'];   // the company that issued THIS ticket (4 Oct 2026)
        $pnr     = (string) ($booking['pnr'] ?? '');
        $money   = inr($amount);
        require_once INCLUDE_PATH . '/fare.php';
        $days    = Fare::refundDays();   // D8: one source for "5–7 working days"

        if (!empty($booking['contact_email'])) {
            self::email(
                (string) $booking['contact_email'],
                'Refund approved · ' . $pnr,
                self::wrapEmail(
                    'Refund approved ✅',
                    '<p>Namaste,</p>'
                    . '<p>Your refund for booking <strong>' . e($pnr) . '</strong> has been approved.</p>'
                    . '<p>Amount: <strong>' . e($money) . '</strong></p>'
                    . ($ref !== '' ? '<p>Reference: <strong>' . e($ref) . '</strong></p>' : '')
                    . '<p>It normally reaches your account within ' . e($days) . ' working days, depending on your bank.</p>'
                    . '<p>' . e($company) . '</p>'
                )
            );
        }

        if (empty($booking['contact_phone'])) {
            return;
        }

        $text = "💰 " . $company . "\n"
              . "Refund approved / रिफंड स्वीकृत — " . $pnr . "\n"
              . "Amount: " . $money . "\n"
              . ($ref !== '' ? "Reference: " . $ref . "\n" : '')
              . "\n" . $days . " working days bhitra tapaiko account ma pugcha.\n"
              . "It should reach your account within " . $days . " working days.";

        self::whatsapp((string) $booking['contact_phone'], $text, null, self::countryHint($booking));
        self::sms(
            (string) $booking['contact_phone'],
            $company . ': Refund of ' . $money . ' approved for ' . $pnr
                . ($ref !== '' ? ' (ref ' . $ref . ')' : '') . '. Allow ' . $days . ' working days.',
            self::countryHint($booking),
            (int) ($booking['id'] ?? 0) ?: null
        );
    }

    /**
     * A refund request was declined — say why, in plain language, and give
     * the customer somewhere to go with it.
     */
    public static function refundDenied(array $booking, string $reason): void
    {
        if (!Settings::getBool('refund_notify_customer', true)) {
            return;
        }

        $company  = Settings::getString('company_name', APP_NAME);
        $pnr      = (string) ($booking['pnr'] ?? '');
        $helpline = Settings::officePhone();

        if (!empty($booking['contact_email'])) {
            self::email(
                (string) $booking['contact_email'],
                'About your refund · ' . $pnr,
                self::wrapEmail(
                    'Refund not approved',
                    '<p>Namaste,</p>'
                    . '<p>We could not approve the refund for booking <strong>' . e($pnr) . '</strong>.</p>'
                    . '<p>Reason: ' . e($reason) . '</p>'
                    . ($helpline !== '' ? '<p>If you think this is a mistake, please call ' . e($helpline) . '.</p>' : '')
                    . '<p>' . e($company) . '</p>'
                )
            );
        }

        if (empty($booking['contact_phone'])) {
            return;
        }

        $text = "ℹ️ " . $company . "\n"
              . "Refund " . $pnr . " could not be approved.\n"
              . "Reason: " . $reason . "\n"
              . ($helpline !== '' ? "\nGalti jasto lagcha bhane call garnuhos: " . $helpline : '');

        self::whatsapp((string) $booking['contact_phone'], $text, null, self::countryHint($booking));
    }


    /**
     * Standard branded email shell.
     */
    public static function wrapEmail(string $heading, string $bodyHtml): string
    {
        $company = e(Settings::getString('company_name', APP_NAME));

        return '<!doctype html><html><body style="margin:0;background:#f4f4f7;font-family:Arial,Helvetica,sans-serif">'
            . '<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px">'
            . '<table width="600" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:10px;overflow:hidden">'
            . '<tr><td style="background:#1a3a6a;padding:22px 28px">'
            . '<span style="color:#fff;font-size:20px;font-weight:bold">' . $company . '</span><br>'
            . '<span style="color:#ffd700;font-size:12px">India ⇄ Nepal · International Bus</span></td></tr>'
            . '<tr><td style="padding:28px"><h2 style="margin:0 0 14px;color:#1a3a6a">' . e($heading) . '</h2>'
            . '<div style="color:#333;font-size:14px;line-height:1.6">' . $bodyHtml . '</div></td></tr>'
            . '<tr><td style="background:#faf7ff;padding:16px 28px;color:#888;font-size:12px">'
            . 'This is an automated message from ' . $company . '. Please do not reply.</td></tr>'
            . '</table></td></tr></table></body></html>';
    }
}
