<?php
/**
 * =====================================================================
 *  ApiV2 — the kit behind /api/v2 (2 Dec 2026, av1 Session A Part 1).
 *
 *  One front controller (api/v2/index.php) + one route table
 *  (api/v2/routes.php) + plain handler functions (api/v2/h/*.php).
 *  This class is the one place for: route match, switch, auth carrier,
 *  rate limit, CORS, cursor paging, idempotency and the envelope.
 *
 *    success  {"ok":true,"data":…,"meta":{"next_cursor":…},"req_id":"…"}
 *    failure  {"ok":false,"error":{"code","msg_ne","msg_en","fields"},"req_id":"…"}
 *
 *  Inside v2 nothing calls Auth::require*, Security::require* or
 *  Response::* - those print the v1 shape or redirect. Handlers throw
 *  ApiV2Error (or let any Throwable fall to a 500 INTERNAL envelope).
 *
 *  Auth = two carriers, one resolver ApiV2::subject():
 *    1. the existing PHP session cookie (web + TWA apps, same origin);
 *       writes need the existing CSRF token in X-CSRF-Token;
 *    2. Authorization: Bearer <api_tokens access token> (native apps).
 *       The session is then filled IN MEMORY only (never saved, no cookie),
 *       so Auth::can(), BookingService and Seats work unchanged.
 *    Driver routes also take the existing X-Driver-Token (DriverAuth).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/** A refusal with a stable code. The kit turns it into the failure envelope. */
final class ApiV2Error extends RuntimeException
{
    /** @param array<string, string> $fields */
    public function __construct(
        public readonly string $errCode,
        public readonly int $status = 400,
        public readonly string $msgNe = '',
        public readonly string $msgEn = '',
        public readonly array $fields = [],
        public readonly int $retryAfter = 0,
    ) {
        parent::__construct($errCode . ': ' . ($msgEn !== '' ? $msgEn : $errCode), $status);
    }
}

final class ApiV2
{
    /** Stable error codes => [HTTP status, Nepali, English]. Mirrored in docs/api-v2/ERRORS.md (test-checked). */
    public const ERRORS = [
        'API_OFF'                  => [404, 'यो सेवा अहिले बन्द छ।', 'This API is switched off.'],
        'NOT_FOUND'                => [404, 'भेटिएन।', 'Not found.'],
        'METHOD_NOT_ALLOWED'       => [405, 'यो तरिका मिलेन।', 'Method not allowed.'],
        'BAD_REQUEST'              => [400, 'अनुरोध मिलेन।', 'Bad request.'],
        'VALIDATION'               => [422, 'रातो देखिएका ठाउँ जाँच्नुहोस्।', 'Please check the highlighted fields.'],
        'AUTH_REQUIRED'            => [401, 'पहिले लगइन गर्नुहोस्।', 'Please sign in first.'],
        'TOKEN_INVALID'            => [401, 'लगइन पुरानो भयो, फेरि लगइन गर्नुहोस्।', 'Sign-in token is not valid. Sign in again.'],
        'TOKEN_EXPIRED'            => [401, 'लगइन समय सकियो, नवीकरण गर्नुहोस्।', 'Access token expired. Refresh it.'],
        'REFRESH_REUSED'           => [401, 'सुरक्षाका लागि यो फोनको लगइन बन्द गरियो।', 'An old refresh token was reused; this sign-in was ended for safety.'],
        'DEVICE_REVOKED'           => [401, 'यो फोन हटाइएको छ, फेरि लगइन गर्नुहोस्।', 'This device was removed. Sign in again.'],
        'CSRF'                     => [419, 'पृष्ठ पुरानो भयो, रिफ्रेस गर्नुहोस्।', 'Security token expired. Refresh and try again.'],
        'FORBIDDEN'                => [403, 'यो काम गर्ने अनुमति छैन।', 'You do not have permission to do that.'],
        'PASSWORD_CHANGE_REQUIRED' => [403, 'पहिले अस्थायी पासवर्ड बदल्नुहोस्।', 'Change your temporary password first.'],
        'ROLE_NOT_ALLOWED'         => [403, 'यो भूमिकाले एपबाट लगइन गर्न मिल्दैन।', 'This role cannot sign in with an app token yet.'],
        'ACCOUNT_INACTIVE'         => [403, 'खाता बन्द छ, कार्यालयसँग सम्पर्क गर्नुहोस्।', 'This account is not active. Contact the office.'],
        'RATE_LIMITED'             => [429, 'धेरै पटक भयो, केही बेरपछि फेरि गर्नुहोस्।', 'Too many requests. Try again shortly.'],
        'OTP_INVALID'              => [422, 'कोड मिलेन।', 'That code is not right.'],
        'OTP_EXPIRED'              => [422, 'कोडको समय सकियो, नयाँ माग्नुहोस्।', 'That code expired. Ask for a new one.'],
        'OTP_UNAVAILABLE'          => [503, 'अहिले कोड पठाउन सकिएन।', 'A code cannot be sent right now.'],
        'PICK_REQUIRED'            => [409, 'कुन खाता खोल्ने हो, छान्नुहोस्।', 'This number has several accounts: pick one.'],
        'PIN_INVALID'              => [422, 'PIN मिलेन।', 'That PIN is not right.'],
        'PIN_LOCKED'               => [429, 'धेरै गलत PIN, केही बेर पर्खनुहोस्।', 'Too many wrong PINs. Wait a while.'],
        'DEVICE_NOT_TRUSTED'       => [403, 'यो फोन अझै विश्वसनीय छैन, कोडबाट लगइन गर्नुहोस्।', 'This device is not trusted yet. Sign in with a code.'],
        'SEAT_TAKEN'               => [409, 'यो सिट अरूले लिइसके।', 'That seat was just taken.'],
        'IDEMPOTENCY_KEY_REQUIRED' => [400, 'Idempotency-Key चाहिन्छ।', 'This request needs an Idempotency-Key header.'],
        'IDEMPOTENCY_MISMATCH'     => [409, 'एउटै key अर्को अनुरोधमा प्रयोग भयो।', 'This Idempotency-Key was used with a different body.'],
        'IDEMPOTENCY_IN_PROGRESS'  => [409, 'यो अनुरोध चलिरहेको छ।', 'This request is still being processed.'],
        'HANDOFF_INVALID'          => [401, 'यो लिंक पुरानो वा प्रयोग भइसकेको छ।', 'This hand-off link is used or expired.'],
        'DRIVER_OFF'               => [503, 'ड्राइभर एप कार्यालयले बन्द गरेको छ।', 'The driver app is switched off by the office.'],
        'CONFLICT'                 => [409, 'यो अहिले मिलेन (अर्को फोन / अवस्था)।', 'Conflict with the current state.'],
        'TOO_LARGE'                => [413, 'धेरै ठूलो भयो।', 'That is too large to send.'],
        'UNSUPPORTED_ENCODING'     => [415, 'यो ढाँचा मिलेन।', 'Send this without gzip.'],
        'UNAVAILABLE'              => [503, 'सेवा अहिले उपलब्ध छैन।', 'Service unavailable.'],
        'INTERNAL'                 => [500, 'हाम्रो तर्फबाट समस्या भयो, फेरि प्रयास गर्नुहोस्।', 'Something went wrong at our end. Please try again.'],
        // cb1 (3 Dec 2026, Part 2 booking + payment)
        'BOOKING_RULE'             => [409, 'बुकिङको नियमले यो मिलेन।', 'A booking rule refused this. Read the message.'],
        'UTR_USED'                 => [409, 'यो UTR पहिले नै प्रयोग भइसकेको छ।', 'This UTR has already been used.'],
        'PAY_NOT_OPEN'             => [409, 'यो बुकिङमा अहिले भुक्तानी लिन मिल्दैन।', 'This booking takes no payment now (paid, cancelled or expired).'],
        'WRONG_PAY_METHOD'         => [409, 'यो बुकिङका लागि यो भुक्तानी तरिका होइन।', 'This way to pay is not for this booking (Nepal = Fonepay QR, India = UPI).'],
        'GATEWAY_OFF'              => [503, 'कार्ड / नेट बैंकिङ अहिले बन्द छ।', 'Card / net banking is switched off.'],
        'TICKET_NOT_READY'         => [409, 'बुकिङ पक्का भएपछि मात्र टिकट आउँछ।', 'The ticket is ready once the booking is confirmed.'],
        'CANCEL_REFUSED'           => [409, 'यो अनुरोध अहिले पठाउन मिलेन।', 'This request cannot be sent now. Read the message.'],
        'COD_OTP_REQUIRED'         => [409, 'बसमा तिर्न पहिले मोबाइल कोड चाहिन्छ।', 'Pay at boarding needs the mobile code first.'],
        // ag1 (3 Dec 2026, Part 3: agent / counter staff app)
        'SALE_REFUSED'             => [409, 'यो टिकट अहिले बेच्न मिलेन।', 'This ticket cannot be sold right now.'],
        'PLAN_CHANGED'             => [409, 'बस, सिट वा भाडा बदलियो, फेरि हेर्नुहोस्।', 'The bus, seat or fare shown has changed. Plan again.'],
        'SEAT_NOT_SELLABLE'        => [409, 'यो सिट यो यात्रीलाई यो बसमा मिल्दैन।', 'That seat cannot be sold for this passenger on this bus.'],
        'FEATURE_OFF'              => [409, 'यो सुविधा कार्यालयले बन्द गरेको छ।', 'The office has switched this feature off.'],
        'REQUEST_REFUSED'          => [422, 'यो अनुरोध अहिले लिन मिलेन।', 'This request cannot be accepted right now.'],
        'SCAN_REFUSED'             => [409, 'यो टिकट अहिले चढाउन मिल्दैन।', 'This ticket cannot be boarded now.'],
        'OFFLINE_PAID_REFUSED'     => [422, 'भुक्तानी भएको वा अनलाइन तिरेको टिकट अफलाइनबाट लिइँदैन।', 'A paid or online-payment booking is never taken through offline sync.'],
        // mod1 (3 Dec 2026, Part 5): service modules + orders + parcel pilot
        'MODULE_OFF'                 => [404, 'यो सेवा अहिले बन्द छ, छिट्टै आउँदैछ।', 'This service is not open yet.'],
        'PARCEL_RATES_MISSING'       => [503, 'पार्सलको दर अझै राखिएको छैन।', 'Parcel rates are not set yet.'],
        'PARCEL_TERMS_MISSING'       => [503, 'पार्सलका नियम अझै राखिएका छैनन्, छिट्टै आउँदैछ।', 'Parcel terms are not published yet. Coming soon.'],
        'TERMS_NOT_ACCEPTED'         => [422, 'नियम पढेर स्वीकार गर्नुहोस्।', 'Please read and accept the terms.'],
        'ORDER_STATUS_INVALID'       => [409, 'यो अवस्थामा त्यो काम मिल्दैन।', 'That is not allowed in the order\'s current status.'],
        'PAYMENT_REF_USED'           => [409, 'यो कारोबार नम्बर पहिले नै प्रयोग भइसकेको छ।', 'This transaction number was already used.'],
        'PAYMENT_METHOD_UNAVAILABLE' => [503, 'यो भुक्तानी तरिका अहिले खुला छैन।', 'This payment method is not set up yet.'],
        // sec1
        'ADMIN_2FA_REQUIRED'       => [403, 'एपको लागि दोस्रो जाँच चाहिन्छ (WhatsApp कोड वा पासकी)।', 'Office accounts need a second step (WhatsApp code or passkey) for an app token.'],
        'ASSISTANT_UNAVAILABLE'    => [503, 'सहायक अहिले जवाफ दिन सक्दैन।', 'The assistant cannot answer right now.'],
    ];

    /** sec1 (3 Dec 2026): office roles that get an app token only after a second step, behind api_v2_admin_bearer_on. */
    public const ADMIN_BEARER_ROLES = ['superadmin', 'manager', 'accountant'];

    /** Origins a native shell runs on. Bearer only, never Allow-Credentials. */
    public const CORS_ORIGINS = ['https://localhost', 'capacitor://localhost'];

    public const MAX_LIMIT = 100;

    private static string $reqId = '';
    private static float $started = 0.0;
    /** @var array<string, mixed> */
    public static array $meta = [];
    /** Which carrier answered subject(): cookie | bearer | driver | none. */
    public static string $carrier = 'none';
    /** @var array<string, mixed>|null the api_tokens row of a bearer request */
    public static ?array $tokenRow = null;
    /** @var array<string, mixed>|null cached subject */
    private static ?array $subject = null;
    private static bool $subjectResolved = false;
    /** @var array<string, mixed>|null DriverAuth::current() of this request */
    public static ?array $driver = null;
    /** The api_idempotency row reserved for this request (0 = none). */
    public static int $idemRow = 0;
    /** True on a cross-origin (CORS) request: the cookie carrier is never used there. */
    private static bool $crossOrigin = false;

    /* ================================================================
     *  Request id, path, route match
     * ================================================================ */

    public static function reqId(): string
    {
        if (self::$reqId === '') {
            self::$reqId = bin2hex(random_bytes(8));
            self::$started = microtime(true);
        }
        return self::$reqId;
    }

    /** The v2 path: ?r= wins, else REQUEST_URI after /api/v2 (index.php itself stripped). */
    public static function path(): string
    {
        $r = $_GET['r'] ?? null;
        if (is_string($r) && $r !== '') {
            $p = $r;
        } else {
            $p = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            $p = rawurldecode($p);
            $at = strpos($p, '/api/v2');
            $p = $at === false ? '/' : substr($p, $at + 7);
            if (str_starts_with($p, '/index.php')) {
                $p = substr($p, 10);
            }
        }
        $p = '/' . trim(preg_replace('#/+#', '/', $p) ?? '', '/');
        return $p === '' ? '/' : $p;
    }

    public static function method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }

    /**
     * Match METHOD + path against the route table. Keys look like 'GET /seats' or
     * 'DELETE /me/devices/{id}'. Returns [key, route, params] or null; a path that
     * exists under another method gives ['__405', …].
     *
     * @param array<string, array<string, mixed>> $routes
     * @return array{0:string,1:array<string,mixed>,2:array<string,string>}|null
     */
    public static function match(array $routes, string $method, string $path): ?array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        $pathHit = false;
        foreach ($routes as $key => $route) {
            [$m, $pattern] = explode(' ', $key, 2);
            $rx = '#^' . preg_replace('#\\\\\{([a-z_]+)\\\\\}#', '(?P<$1>[A-Za-z0-9_-]{1,64})', preg_quote($pattern, '#')) . '$#';
            if (preg_match($rx, $path, $mm) !== 1) {
                continue;
            }
            if ($m !== $method) {
                $pathHit = true;
                continue;
            }
            $params = [];
            foreach ($mm as $k => $v) {
                if (is_string($k)) {
                    $params[$k] = $v;
                }
            }
            return [$key, $route, $params];
        }
        return $pathHit ? ['__405', [], []] : null;
    }

    /* ================================================================
     *  Errors and envelope
     * ================================================================ */

    /** @param array<string, string> $fields */
    public static function fail(string $code, array $fields = [], string $msgEn = '', string $msgNe = '', int $status = 0): never
    {
        $def = self::ERRORS[$code] ?? self::ERRORS['BAD_REQUEST'];
        throw new ApiV2Error($code, $status > 0 ? $status : $def[0], $msgNe !== '' ? $msgNe : $def[1], $msgEn !== '' ? $msgEn : $def[2], $fields);
    }

    /** CORS + id + no-sniff headers; called once, before anything else is printed. */
    public static function startHeaders(): void
    {
        self::reqId();
        if (headers_sent()) {
            return;
        }
        header('X-Request-Id: ' . self::$reqId);
        header('X-Content-Type-Options: nosniff');
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && in_array($origin, self::CORS_ORIGINS, true)) {
            self::$crossOrigin = true;
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Vary: Origin');
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key, X-Request-Id, X-SHG-Device, X-Driver-Token, If-None-Match');
            header('Access-Control-Expose-Headers: X-Request-Id, ETag, Retry-After');
            header('Access-Control-Max-Age: 600');
        } elseif ($origin !== '' && !self::sameOrigin($origin)) {
            self::$crossOrigin = true;   // a foreign page: no CORS headers, and its cookies are never trusted
        }
    }

    private static function sameOrigin(string $origin): bool
    {
        $host = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $self = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return $host !== '' && $host === $self;
    }

    /**
     * Print the success envelope and stop.
     *
     * @param array<string, mixed> $route
     */
    public static function sendOk(mixed $data, array $route = [], int $status = 200): never
    {
        $meta = self::$meta;
        $payload = ['ok' => true, 'data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }
        $cache = (int) ($route['cache'] ?? 0);
        if ($cache > 0 && $status === 200 && !headers_sent() && class_exists('HttpCache')) {
            HttpCache::optIn();
            if (Response::$etag) {
                // The tag covers data + meta only: req_id changes on every answer.
                $tag = HttpCache::tagFor((string) json_encode([$data, $meta], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
                header('ETag: ' . $tag);
                if (HttpCache::matches($tag)) {
                    $cookie = preg_grep('/^Set-Cookie:/i', headers_list()) !== [];
                    header('Cache-Control: ' . ($cookie ? 'private' : 'public') . ', max-age=' . $cache);
                    http_response_code(304);
                    self::logLine(304);
                    exit;
                }
            }
        }
        self::emit($payload, $status, $cache);
    }

    /** Print the failure envelope for $e and stop. */
    public static function sendError(ApiV2Error $e): never
    {
        if ($e->retryAfter > 0 && !headers_sent()) {
            header('Retry-After: ' . $e->retryAfter);
        }
        $err = ['code' => $e->errCode, 'msg_ne' => $e->msgNe, 'msg_en' => $e->msgEn];
        if ($e->fields !== []) {
            $err['fields'] = $e->fields;
        }
        self::emit(['ok' => false, 'error' => $err], $e->status, 0);
    }

    /** @param array<string, mixed> $payload */
    private static function emit(array $payload, int $status, int $cache): never
    {
        $payload['req_id'] = self::reqId();
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            if ($cache > 0 && $status === 200) {
                $cookie = preg_grep('/^Set-Cookie:/i', headers_list()) !== [];
                header('Cache-Control: ' . ($cookie ? 'private' : 'public') . ', max-age=' . $cache);
            } else {
                header('Cache-Control: no-store, no-cache, must-revalidate');
                header('Pragma: no-cache');
            }
        }
        $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (self::$idemRow > 0) {
            try {
                self::idemStore(self::$idemRow, $status, $body);
            } catch (Throwable $e) {
                Logger::warning('api.v2 idempotency store failed: ' . $e->getMessage(), ['req_id' => self::reqId()], 'api');
            }
            self::$idemRow = 0;
        }
        self::logLine($status);
        if (self::method() !== 'HEAD') {
            echo $body;
        }
        exit;
    }

    private static function logLine(int $status): void
    {
        try {
            $s = self::$subject;
            Logger::info('api.v2', [
                'req_id' => self::reqId(), 'method' => self::method(), 'path' => self::path(), 'status' => $status,
                'ms' => (int) round((microtime(true) - self::$started) * 1000),
                'who' => $s !== null ? $s['kind'] . ':' . $s['id'] : '-', 'carrier' => self::$carrier,
            ], 'api');
        } catch (Throwable $e) {
            // logging is never the reason an answer fails
        }
    }

    /* ================================================================
     *  Input
     * ================================================================ */

    /** @return array<string, mixed> JSON body (or form post) */
    public static function body(): array
    {
        return Response::input();
    }

    public static function rawBody(): string
    {
        static $raw = null;
        if ($raw === null) {
            $raw = (string) file_get_contents('php://input');
        }
        return $raw;
    }

    public static function str(array $src, string $key, int $max = 120): string
    {
        $v = $src[$key] ?? '';
        return is_scalar($v) ? Security::clean((string) $v, $max) : '';
    }

    public static function int(array $src, string $key, int $default = 0): int
    {
        $v = $src[$key] ?? null;
        return is_numeric($v) ? (int) $v : $default;
    }

    /* ================================================================
     *  Paging: keyset, newest first. ?limit=20 (max 100) &cursor=<base64url of last id>
     * ================================================================ */

    public static function limit(int $default = 20): int
    {
        $l = (int) ($_GET['limit'] ?? $default);
        return max(1, min(self::MAX_LIMIT, $l > 0 ? $l : $default));
    }

    /** The id the client stopped at (exclusive), or null for the first page. */
    public static function afterId(): ?int
    {
        $c = (string) ($_GET['cursor'] ?? '');
        if ($c === '') {
            return null;
        }
        $raw = base64_decode(strtr($c, '-_', '+/'), true);
        if ($raw === false || preg_match('/^\d{1,19}$/', $raw) !== 1) {
            self::fail('VALIDATION', ['cursor' => 'Not a cursor from this API.']);
        }
        return (int) $raw;
    }

    public static function cursorFor(int $id): string
    {
        return rtrim(strtr(base64_encode((string) $id), '+/', '-_'), '=');
    }

    /**
     * Cut a fetched page (limit + 1 rows, newest first) and set meta.next_cursor.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function page(array $rows, int $limit, string $idKey = 'id'): array
    {
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : end($rows);
        self::$meta['next_cursor'] = ($more && is_array($last)) ? self::cursorFor((int) $last[$idKey]) : null;
        return array_values($rows);
    }

    /* ================================================================
     *  Auth: carriers + one resolver
     * ================================================================ */

    /** 'Bearer <48 hex>' from Authorization, or ''. */
    public static function bearer(): string
    {
        $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (stripos($auth, 'Bearer ') !== 0) {
            return '';
        }
        $t = trim(substr($auth, 7));
        return preg_match('/^[a-f0-9]{48}$/', $t) === 1 ? $t : 'x';   // 'x' = present but malformed
    }

    public static function driverHeader(): string
    {
        $t = (string) ($_SERVER['HTTP_X_DRIVER_TOKEN'] ?? '');
        return preg_match('/^[a-f0-9]{48}$/', $t) === 1 ? $t : '';
    }

    /** Called by index.php BEFORE bootstrap: a token request must never start or save a session. */
    public static function wantsStateless(): bool
    {
        return (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== '' || (string) ($_SERVER['HTTP_X_DRIVER_TOKEN'] ?? '') !== '';
    }

    /**
     * Called right after bootstrap on a token request: whatever session bootstrap
     * started is dropped unsaved and its cookie unsent; $_SESSION becomes a plain
     * in-memory array the bearer fills.
     */
    public static function detachSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        if (!headers_sent()) {
            header_remove('Set-Cookie');
        }
        $_SESSION = [];
    }

    /**
     * Who is calling. {kind: customer|staff|driver, id, role, perms[], name, carrier}
     * or null for a guest. $want = the route's auth: public|any|customer|staff|driver.
     *
     * @return array<string, mixed>|null
     */
    public static function subject(string $want = 'any'): ?array
    {
        if (self::$subjectResolved) {
            return self::$subject;
        }
        self::$subjectResolved = true;

        $bearer = self::bearer();
        $driverTok = self::driverHeader();

        if ($bearer !== '') {
            if ($bearer === 'x') {
                self::fail('TOKEN_INVALID');
            }
            require_once INCLUDE_PATH . '/apitokens.php';
            $row = ApiTokens::resolveAccess($bearer);   // throws TOKEN_* / DEVICE_REVOKED
            if ($row === null && $want === 'driver') {
                $driverTok = $bearer;   // a driver phone may send its X-Driver-Token as a Bearer
            } elseif ($row === null) {
                self::fail('TOKEN_INVALID');
            } else {
                if (!Settings::getBool('api_v2_auth_on', false)) {
                    self::fail('TOKEN_INVALID', [], 'App tokens are switched off.');
                }
                self::$tokenRow = $row;
                self::$carrier = 'bearer';
                self::$subject = self::fillSessionFromToken($row);
                return self::$subject;
            }
        }

        if ($driverTok !== '') {
            require_once INCLUDE_PATH . '/driverauth.php';
            $d = DriverAuth::current($driverTok);
            if ($d === null) {
                self::fail('TOKEN_INVALID');
            }
            self::$driver = $d;
            self::$carrier = 'driver';
            self::$subject = ['kind' => 'driver', 'id' => (int) $d['driverId'], 'role' => (string) $d['role'],
                'perms' => [], 'name' => (string) $d['name'], 'device_id' => (int) $d['deviceId'], 'carrier' => 'driver'];
            return self::$subject;
        }

        if (self::$crossOrigin) {
            return null;   // a cross-origin page never rides on the visitor's cookie
        }

        $staff = null;
        $user  = null;
        if ($want === 'staff' || $want === 'any' || $want === 'public') {
            $staff = Auth::admin();
        }
        if ($want === 'customer' || $want === 'any' || $want === 'public') {
            $user = Auth::user();
        }
        if ($want === 'any' || $want === 'public') {
            // One browser may hold both: the door decides who answers.
            if ($staff !== null && $user !== null) {
                require_once INCLUDE_PATH . '/opshub.php';
                if (!OpsHub::onStaffHost()) {
                    $staff = null;
                }
            }
        }
        if ($staff !== null) {
            self::$carrier = 'cookie';
            self::$subject = self::staffSubject($staff);
        } elseif ($user !== null) {
            self::$carrier = 'cookie';
            self::$subject = ['kind' => 'customer', 'id' => (int) $user['id'], 'role' => 'customer', 'perms' => [],
                'name' => (string) ($user['name'] ?? ''), 'carrier' => 'cookie'];
        }
        return self::$subject;
    }

    /** @param array<string, mixed> $admin session array */
    private static function staffSubject(array $admin): array
    {
        $role = (string) ($admin['role'] ?? '');
        $perms = $role === 'superadmin' ? array_map('strval', array_keys(Auth::permissionList())) : Auth::rolePermissions($role);
        $extra = is_array($admin['permissions'] ?? null) ? $admin['permissions'] : [];
        $perms = array_values(array_unique(array_merge($perms, array_map('strval', $extra))));
        sort($perms);
        return ['kind' => 'staff', 'id' => (int) $admin['id'], 'role' => $role, 'perms' => $perms,
            'name' => (string) ($admin['full_name'] ?? ''), 'carrier' => self::$carrier,
            'must_change_pw' => !empty($admin['must_change_pw'])];
    }

    /**
     * Bearer: re-check the account now, then fill the session in memory so the
     * existing classes (Auth::can, BookingService, Seats) work unchanged.
     *
     * @param array<string, mixed> $row api_tokens row
     * @return array<string, mixed>
     */
    private static function fillSessionFromToken(array $row): array
    {
        $_SESSION = is_array($_SESSION ?? null) ? $_SESSION : [];
        $_SESSION['lock_token'] = (string) $row['lock_token'];
        $id = (int) $row['subject_id'];
        if ($row['subject_kind'] === 'staff') {
            $a = Database::fetch(
                'SELECT id, username, full_name, role, permissions, is_active, must_change_pw, locked_until FROM admins WHERE id = :id',
                ['id' => $id]
            );
            if ($a === null || (int) $a['is_active'] !== 1
                || (!empty($a['locked_until']) && strtotime((string) $a['locked_until']) > time())) {
                require_once INCLUDE_PATH . '/apitokens.php';
                ApiTokens::revoke((int) $row['id'], $a === null ? 'account deleted' : 'account inactive');
                self::fail('ACCOUNT_INACTIVE', [], '', '', 401);
            }
            if (!self::tokenRoleOk((string) $a['role'], (string) ($row['door'] ?? ''))) {
                self::fail('ROLE_NOT_ALLOWED');
            }
            /* Deliberately no 'checked_at': Auth::admin() then skips its own 30 s re-check
               (and AdminSessions, which knows nothing of tokens) - this function IS that check. */
            $_SESSION[ADMIN_SESSION_KEY] = [
                'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'],
                'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions']),
                'must_change_pw' => (int) $a['must_change_pw'] === 1, 'via_otp' => true, 'via' => 'api',
                'logged_in_at' => strtotime((string) $row['created_at']) ?: time(), 'last_seen' => time(), 'qk_ok' => true,
            ];
            return self::staffSubject($_SESSION[ADMIN_SESSION_KEY]);
        }
        $u = Database::fetch('SELECT id, phone, full_name, role, ref_code, is_blocked FROM users WHERE id = :id', ['id' => $id]);
        if ($u === null || (int) $u['is_blocked'] === 1) {
            require_once INCLUDE_PATH . '/apitokens.php';
            ApiTokens::revoke((int) $row['id'], $u === null ? 'account deleted' : 'account blocked');
            self::fail('ACCOUNT_INACTIVE', [], '', '', 401);
        }
        $_SESSION[USER_SESSION_KEY] = [
            'id' => (int) $u['id'], 'phone' => (string) $u['phone'], 'name' => (string) ($u['full_name'] ?? ''),
            'role' => (string) $u['role'], 'ref_code' => (string) ($u['ref_code'] ?? ''),
            'logged_in' => time(), 'last_seen' => time(),
        ];
        return ['kind' => 'customer', 'id' => (int) $u['id'], 'role' => 'customer', 'perms' => [],
            'name' => (string) ($u['full_name'] ?? ''), 'carrier' => 'bearer'];
    }

    /**
     * sec1 (3 Dec 2026): may a staff token of this role (still) be used / refreshed?
     * superadmin / manager / accountant: only a token minted by POST /auth/admin/token
     * (door 'admin2fa', after a second step) and only while api_v2_admin_bearer_on is on -
     * even when login_password_free_on puts them in Auth::otpDoorRoles(). Every other
     * staff role: Auth::otpDoorRoles(), exactly as before.
     */
    public static function tokenRoleOk(string $role, string $door): bool
    {
        if (in_array($role, self::ADMIN_BEARER_ROLES, true)) {
            return $door === 'admin2fa' && Settings::getBool('api_v2_admin_bearer_on', false);
        }
        return in_array($role, Auth::otpDoorRoles(), true);
    }

    /** The seat-hold owner of this caller (session token or the bearer row's). */
    public static function lockToken(): string
    {
        return self::$tokenRow !== null ? (string) self::$tokenRow['lock_token'] : Auth::lockToken();
    }

    /**
     * Enforce the route's auth + perm. Cookie writes need CSRF; a staff account on a
     * temporary password gets no staff power (same rule as bootstrap 6b for /api/).
     *
     * @param array<string, mixed> $route
     * @return array<string, mixed>|null
     */
    public static function authorize(array $route, string $method): ?array
    {
        $want = (string) ($route['auth'] ?? 'public');
        $s = self::subject($want);
        if ($want === 'public') {
            return $s;
        }
        if ($s === null) {
            self::fail('AUTH_REQUIRED');
        }
        if ($want !== 'any' && $s['kind'] !== $want) {
            self::fail($s['kind'] === 'customer' || $want === 'customer' ? 'FORBIDDEN' : 'FORBIDDEN');
        }
        if ($s['carrier'] === 'cookie' && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && empty($route['no_csrf'])) {
            if (!Security::verifyCsrf()) {
                self::fail('CSRF');
            }
        }
        if ($s['kind'] === 'staff' && empty($route['allow_temp_pw'])) {
            $must = !empty($s['must_change_pw']);
            if (!$must) {
                try {
                    $must = (int) Database::scalar('SELECT must_change_pw FROM admins WHERE id = :id', ['id' => (int) $s['id']], 0) === 1;
                } catch (Throwable $e) {
                    $must = false;
                }
            }
            if ($must) {
                self::fail('PASSWORD_CHANGE_REQUIRED');
            }
        }
        $perm = (string) ($route['perm'] ?? '');
        if ($perm !== '' && ($s['kind'] !== 'staff' || !Auth::can($perm))) {
            self::fail('FORBIDDEN');
        }
        return $s;
    }

    /* ================================================================
     *  Rate limit (table rate_limits through Security::rateLimit)
     * ================================================================ */

    /** @param array<string, mixed> $route */
    public static function rate(string $routeKey, array $route): void
    {
        $pair = $route['rate'] ?? [60, 60];
        [$max, $window] = [(int) $pair[0], (int) $pair[1]];
        if ($max <= 0) {
            return;
        }
        $bucket = 'v2_' . substr(trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($routeKey)), '_'), 0, 60);
        $s = self::$subject;
        $who = $s !== null ? $s['kind'] . ':' . $s['id'] : 'ip:' . Security::clientIp();
        if (!Security::rateLimit($bucket, $who, $max, $window)) {
            $d = self::ERRORS['RATE_LIMITED'];
            throw new ApiV2Error('RATE_LIMITED', 429, $d[1], $d[2], [], $window);
        }
    }

    /* ================================================================
     *  Idempotency (Part 2 money / booking POSTs). Header Idempotency-Key.
     * ================================================================ */

    public static function idemSubjectKey(): string
    {
        $s = self::$subject;
        return $s !== null ? $s['kind'] . ':' . $s['id'] : 'anon:' . substr(hash('sha256', self::lockToken()), 0, 24);
    }

    /**
     * Before the handler: replay a stored answer (exits), refuse a mismatch, or reserve the key.
     * Returns the reserved row id.
     */
    public static function idemBegin(string $routeKey): int
    {
        $key = trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? ''));
        if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $key) !== 1) {
            self::fail('IDEMPOTENCY_KEY_REQUIRED');
        }
        $subj = self::idemSubjectKey();
        $hash = self::idemBodyHash();
        $id = Database::insertIgnore('api_idempotency', [
            'subject_key' => $subj, 'idem_key' => $key, 'route' => substr($routeKey, 0, 80), 'body_hash' => $hash,
            'status_code' => 0, 'response_json' => '', 'created_at' => date('Y-m-d H:i:s'),
        ]);
        if ($id > 0) {
            return $id;
        }
        $row = Database::fetch('SELECT id, route, body_hash, status_code, response_json FROM api_idempotency WHERE subject_key = :s AND idem_key = :k',
            ['s' => $subj, 'k' => $key]);
        if ($row === null) {
            self::fail('INTERNAL');
        }
        if (!hash_equals((string) $row['body_hash'], $hash) || (string) $row['route'] !== substr($routeKey, 0, 80)) {
            self::fail('IDEMPOTENCY_MISMATCH');
        }
        if ((int) $row['status_code'] === 0) {
            self::fail('IDEMPOTENCY_IN_PROGRESS');
        }
        if (!headers_sent()) {
            http_response_code((int) $row['status_code']);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('Idempotent-Replayed: true');
        }
        self::logLine((int) $row['status_code']);
        echo (string) $row['response_json'];
        exit;
    }

    /**
     * What a replay must match. A JSON / urlencoded body: its raw bytes (unchanged). A multipart
     * upload (ag1 fix, 3 Dec 2026): PHP leaves php://input empty there, so the form fields plus each
     * file's name, size and sha1 are hashed instead - two different uploads under one key = MISMATCH.
     */
    public static function idemBodyHash(): string
    {
        $raw = self::rawBody();
        if ($raw !== '' || ($_POST === [] && $_FILES === [])) {
            return hash('sha256', $raw);
        }
        $post = $_POST;
        self::ksortDeep($post);
        $files = [];
        foreach ($_FILES as $field => $f) {
            $names = (array) ($f['name'] ?? []);
            $tmps  = (array) ($f['tmp_name'] ?? []);
            $sizes = (array) ($f['size'] ?? []);
            array_walk_recursive($tmps, static function ($tmp, $k) use (&$files, $field, $names, $sizes): void {
                $tmp = (string) $tmp;
                $files[] = [(string) $field, (string) $k, (string) ($names[$k] ?? ''), (int) ($sizes[$k] ?? 0),
                    ($tmp !== '' && is_file($tmp)) ? (string) sha1_file($tmp) : ''];
            });
        }
        sort($files);
        return hash('sha256', 'multipart:' . json_encode([$post, $files], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param array<mixed> $a */
    private static function ksortDeep(array &$a): void
    {
        ksort($a);
        foreach ($a as &$v) {
            if (is_array($v)) {
                self::ksortDeep($v);
            }
        }
        unset($v);
    }

    /** After the handler: keep the answer (never a 5xx: the client may retry those). */
    public static function idemStore(int $id, int $status, string $json): void
    {
        if ($id <= 0) {
            return;
        }
        if ($status >= 500) {
            Database::delete('api_idempotency', 'id = :id', ['id' => $id]);
            return;
        }
        Database::update('api_idempotency', ['status_code' => $status, 'response_json' => $json], 'id = :id', ['id' => $id]);
    }

    /** Rows older than 48 h (cron/rotate.php). */
    public static function pruneIdempotency(int $hours = 48): int
    {
        try {
            return Database::run('DELETE FROM api_idempotency WHERE created_at < :t', ['t' => date('Y-m-d H:i:s', time() - $hours * 3600)]);
        } catch (Throwable $e) {
            return 0;   // table not there yet
        }
    }

    /** Switches on right now (names only) for /health. */
    public static function switchesOn(): array
    {
        $on = [];
        foreach (['api_v2_on', 'api_v2_auth_on', 'api_v2_home_on', 'sajilo_ui_on', 'api_etag_on', 'api_stateless_on',
                  'api_v2_admin_bearer_on', 'ai_agent_on', 'wa_campaign_on', 'api_v2_monitor_on'] as $k) {
            if (Settings::getBool($k, false)) {
                $on[] = $k;
            }
        }
        return $on;
    }
}
