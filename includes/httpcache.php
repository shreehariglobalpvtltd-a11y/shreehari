<?php
/**
 * =====================================================================
 *  includes/httpcache.php - ETag / 304 for cacheable public JSON
 *  (2 Dec 2026, wc1 SRV-2; switch api_etag_on, default OFF).
 *
 *  After max-age runs out a browser asks again and, today, gets the whole
 *  timetable / directory / explore body again even when nothing changed.
 *  With the switch on, an endpoint that opted in sends a weak ETag (a hash
 *  of the exact JSON it would send) and answers a matching If-None-Match
 *  with 304 and no body - a few hundred bytes instead of tens of KB on a
 *  slow Nepal / roaming link.
 *
 *  Use (after Response::$publicCacheSeconds = N;):
 *      require_once INCLUDE_PATH . '/httpcache.php';
 *      HttpCache::optIn();
 *
 *  Weak tag on purpose: nginx's brotli / gzip rewrites a strong tag, a
 *  weak one survives. Only 200 answers with a public max-age are tagged
 *  (Response::json decides); errors and no-store answers never are.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class HttpCache
{
    /** Switch the ETag hook on for this answer when the office switch is on. */
    public static function optIn(): void
    {
        Response::$etag = Settings::getBool('api_etag_on', false);
    }

    /** W/"<20 hex>" for this exact body. */
    public static function tagFor(string $body): string
    {
        return 'W/"' . substr(sha1($body), 0, 20) . '"';
    }

    /**
     * Does the request's If-None-Match name this tag? Weak comparison
     * (RFC 9110 13.1.2): W/ is ignored on both sides; '*' matches anything.
     */
    public static function matches(string $tag, ?string $ifNoneMatch = null): bool
    {
        $header = $ifNoneMatch ?? (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        if ($header === '') {
            return false;
        }
        $bare = preg_replace('/^W\//', '', $tag);
        foreach (explode(',', $header) as $one) {
            $one = trim($one);
            if ($one === '*') {
                return true;
            }
            if ($one !== '' && preg_replace('/^W\//', '', $one) === $bare) {
                return true;
            }
        }
        return false;
    }

    /**
     * Called by Response::json just before it echoes a tagged body: sends
     * the ETag and, on a match, ends the request with 304 and no body.
     */
    public static function revalidate(string $body): void
    {
        if (headers_sent()) {
            return;
        }
        $tag = self::tagFor($body);
        header('ETag: ' . $tag);
        if (self::matches($tag)) {
            http_response_code(304);
            exit;
        }
    }
}
