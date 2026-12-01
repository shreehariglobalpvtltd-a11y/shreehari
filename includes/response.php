<?php
/**
 * =====================================================================
 *  Response — uniform JSON envelope for every API endpoint.
 *
 *  Shape:
 *    { "ok": true,  "data": ..., "message": "..." }
 *    { "ok": false, "error": "human readable", "code": 422, "fields": {...} }
 *
 *  The front end only ever has to check `ok`.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class Response
{
    /**
     * Emit JSON and stop.
     *
     * @param array<string, mixed> $payload
     */
    /** Opt-in per endpoint (public, identical-for-everyone data only). 0 = no-store. */
    public static int $publicCacheSeconds = 0;

    /**
     * Opt-in per endpoint: the most bytes input() reads from a JSON body.
     * Past it the request ends with 413 before anything is decoded. 0 = no
     * bound (every older endpoint). (27 Sep 2026, agreement applications;
     * ported 2 Oct 2026 with api/agreement-apply.php.)
     */
    public static int $maxInputBytes = 0;

    /**
     * Opt-in per endpoint (2 Dec 2026, wc1 SRV-2): tag a public 200 answer
     * with an ETag and answer a matching If-None-Match with 304. Set only by
     * HttpCache::optIn() (includes/httpcache.php) while api_etag_on is on.
     */
    public static bool $etag = false;

    /** Gzip request bodies (wc1 SRV-4): the unzipped cap when the endpoint set none. */
    public const GZIP_MAX_BYTES = 1048576;

    public static function json(array $payload, int $status = 200): never
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            if (self::$publicCacheSeconds > 0 && $status === 200) {
                /* "public" only when this answer carries no Set-Cookie: a
                   first-time visitor's answer also starts a PHP session, and a
                   shared cache that stored it would hand that session cookie to
                   the next visitor. Such an answer is cached by the visitor's
                   own browser only. */
                $cookie = preg_grep('/^Set-Cookie:/i', headers_list()) !== [];
                header('Cache-Control: ' . ($cookie ? 'private' : 'public') . ', max-age=' . self::$publicCacheSeconds);
            } else {
                header('Cache-Control: no-store, no-cache, must-revalidate');
                header('Pragma: no-cache');
            }
        }

        $body = json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
        // wc1 SRV-2: only a public, cacheable 200 is ever tagged (304 + exit on a match).
        if (self::$etag && $status === 200 && self::$publicCacheSeconds > 0 && is_string($body)
            && class_exists('HttpCache', false)) {
            HttpCache::revalidate($body);
        }
        echo $body;
        exit;
    }

    /**
     * Successful result.
     */
    public static function success(mixed $data = null, string $message = ''): never
    {
        $payload = ['ok' => true];

        if ($data !== null) {
            $payload['data'] = $data;
        }
        if ($message !== '') {
            $payload['message'] = $message;
        }

        self::json($payload, 200);
    }

    /**
     * Failure. `fields` lets the UI highlight individual inputs.
     *
     * @param array<string, string> $fields
     */
    public static function error(string $message, int $status = 400, array $fields = []): never
    {
        $payload = [
            'ok'    => false,
            'error' => $message,
            'code'  => $status,
        ];

        if ($fields !== []) {
            $payload['fields'] = $fields;
        }

        self::json($payload, $status);
    }

    /**
     * Validation failure with per-field messages.
     *
     * @param array<string, string> $fields
     */
    public static function invalid(array $fields, string $message = 'Please check the highlighted fields.'): never
    {
        self::error($message, 422, $fields);
    }

    public static function notFound(string $message = 'Not found.'): never
    {
        self::error($message, 404);
    }

    public static function unauthorized(string $message = 'Please sign in to continue.'): never
    {
        self::error($message, 401);
    }

    public static function forbidden(string $message = 'You do not have permission to do that.'): never
    {
        self::error($message, 403);
    }

    /**
     * Unexpected server-side failure. The visitor sees a generic line;
     * the detail goes to the log.
     */
    public static function serverError(Throwable $e, string $message = 'Something went wrong at our end. Please try again.'): never
    {
        Logger::exception($e);

        if (APP_DEBUG) {
            self::json([
                'ok'    => false,
                'error' => $e->getMessage(),
                'code'  => 500,
                'debug' => [
                    'file'  => $e->getFile(),
                    'line'  => $e->getLine(),
                    'trace' => explode("\n", $e->getTraceAsString()),
                ],
            ], 500);
        }

        self::error($message, 500);
    }

    /**
     * Read and decode a JSON request body.
     *
     * Falls back to $_POST so the same endpoints work from a plain form
     * submit as well as from fetch().
     *
     * @return array<string, mixed>
     */
    public static function input(): array
    {
        static $cached = null;

        if ($cached !== null) {
            return $cached;
        }

        $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));

        if (str_contains($contentType, 'application/json')) {
            $max = self::$maxInputBytes;
            /* wc1 SRV-4 (2 Dec 2026): the driver app may gzip a GPS backlog (about
               1 MB -> 150 KB on a roaming SIM). Only with driver_gzip_in_on; with it
               off a gzip body goes down the old path and decodes to [] as before. */
            if (strtolower(trim((string) ($_SERVER['HTTP_CONTENT_ENCODING'] ?? ''))) === 'gzip'
                && Settings::getBool('driver_gzip_in_on', false)) {
                $decoded = json_decode(self::gunzipInput($max > 0 ? $max : self::GZIP_MAX_BYTES), true);
                $cached = is_array($decoded) ? $decoded : [];
                return $cached;
            }
            $raw = $max > 0
                ? file_get_contents('php://input', false, null, 0, $max + 1)
                : file_get_contents('php://input');
            if ($max > 0 && is_string($raw) && strlen($raw) > $max) {
                self::error('That is too large to send.', 413);
            }
            if ($raw !== false && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $cached = $decoded;
                    return $cached;
                }
            }
            $cached = [];
            return $cached;
        }

        $cached = $_POST;
        return $cached;
    }

    /**
     * Unzip a gzip request body without ever holding more than $cap
     * unzipped bytes (a zip bomb stops at the cap, not at memory_limit).
     * Over the cap = 413, broken gzip = 400. $source is for tests only.
     */
    public static function gunzipInput(int $cap, string $source = 'php://input'): string
    {
        // Gzip adds only a small header to data that will not shrink, so cap + 1 KB bounds the read.
        $readCap = $cap + 1024;
        $zipped = file_get_contents($source, false, null, 0, $readCap + 1);
        if (!is_string($zipped) || $zipped === '') {
            return '';
        }
        if (strlen($zipped) > $readCap) {
            self::error('That is too large to send.', 413);
        }
        $ctx = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($ctx === false) {
            self::error('Could not read the compressed body.', 400);
        }
        $out = '';
        // 4 KB of input at a time: even a 1000:1 bomb grows by at most ~4 MB per step.
        foreach (str_split($zipped, 4096) as $chunk) {
            $part = @inflate_add($ctx, $chunk, ZLIB_SYNC_FLUSH);
            if ($part === false) {
                self::error('Could not read the compressed body.', 400);
            }
            $out .= $part;
            if (strlen($out) > $cap) {
                self::error('That is too large to send.', 413);
            }
        }
        $tail = @inflate_add($ctx, '', ZLIB_FINISH);
        if ($tail === false) {
            self::error('Could not read the compressed body.', 400);
        }
        $out .= $tail;
        if (strlen($out) > $cap) {
            self::error('That is too large to send.', 413);
        }
        return $out;
    }

    /**
     * Pull one value from the decoded request body.
     */
    public static function field(string $key, mixed $default = null): mixed
    {
        $input = self::input();
        return $input[$key] ?? $_GET[$key] ?? $default;
    }

    /**
     * Send a file to the browser as a download and stop.
     */
    public static function download(string $absolutePath, string $downloadName, string $mime = 'application/octet-stream'): never
    {
        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            self::notFound('That file is no longer available.');
        }

        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Content-Disposition: attachment; filename="' . str_replace('"', '', $downloadName) . '"');
            header('Content-Length: ' . (string) filesize($absolutePath));
            header('Cache-Control: private, max-age=0, must-revalidate');
            header('X-Content-Type-Options: nosniff');
        }

        readfile($absolutePath);
        exit;
    }

    /**
     * Render a file inline (PDF preview, QR image).
     */
    public static function inline(string $absolutePath, string $mime): never
    {
        if (!is_file($absolutePath)) {
            self::notFound();
        }

        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string) filesize($absolutePath));
            header('Cache-Control: private, no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
        }

        readfile($absolutePath);
        exit;
    }

    /**
     * Redirect and stop.
     *
     * Internal paths become ROOT-RELATIVE, not APP_URL-absolute: the panel
     * is served on more than one hostname (www.shreehariglobal.in and the
     * staff door shreehariglobal.network), and an absolute Location would
     * throw a .network admin onto .in mid-login — a different session
     * cookie, so it reads as a failed sign-in. Browsers resolve a relative
     * Location against the request host (RFC 7231), which is exactly what
     * every internal redirect wants. Full URLs still pass through as-is.
     */
    public static function redirect(string $path, int $status = 302): never
    {
        $url = str_starts_with($path, 'http') ? $path : '/' . ltrim($path, '/');

        if (!headers_sent()) {
            header('Location: ' . $url, true, $status);
        }
        exit;
    }
}
