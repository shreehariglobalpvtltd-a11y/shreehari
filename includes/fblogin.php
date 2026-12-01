<?php
/**
 * =====================================================================
 *  includes/fblogin.php — "Continue with Facebook", NAME ONLY (1 Dec 2026, otp2).
 *
 *  Owner: "Facebook bata login hunchha bhane Facebook ko naam matra linu, aru
 *  kehi nalinu - commercial jasto simple." Facebook never gives a phone
 *  number, so Facebook can NOT be the proof of who someone is here: it only
 *  fills the name. The account is still the mobile number proven by the
 *  WhatsApp code (CustomerProfile::finishProven puts the name into an EMPTY
 *  name only - a name already on file prints on tickets and is never
 *  replaced by a Facebook display name).
 *
 *  Server-side OAuth code flow (no Facebook JavaScript - the page CSP stays
 *  as it is): /api/fb-login.php?start=1 -> facebook.com dialog (scope
 *  public_profile) -> /api/fb-login.php?code&state -> code -> token (server
 *  to server, appsecret_proof) -> GET /me?fields=name -> $_SESSION only.
 *  Nothing from Facebook is written to the database: no id, no token.
 *
 *  Switch: fb_login_on (default OFF) + fb_login_app_id + the app secret
 *  (sealed with SecretBox, context 'fblogin'). Admin -> OTP & AiSensy.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/secretbox.php';

final class FbLogin
{
    public const SESSION_KEY = 'fb_oauth';
    public const NAME_KEY    = 'fb_login';
    public const STATE_TTL   = 600;
    public const NAME_TTL    = 1800;

    /** Tests replace the Graph calls: fn(string $url): array{http:int, json:array} */
    public static $httpHook = null;

    private function __construct() {}

    public static function appId(): string
    {
        $id = trim(Settings::getString('fb_login_app_id', ''));
        return preg_match('/^\d{5,25}$/', $id) === 1 ? $id : '';
    }

    public static function appSecret(): string
    {
        return SecretBox::open(Settings::getString('fb_login_app_secret_enc', ''), 'fblogin');
    }

    public static function setSecret(string $secret): void
    {
        $secret = trim($secret);
        if (preg_match('/^[a-f0-9]{32}$/i', $secret) !== 1) {
            throw new RuntimeException('App Secret ३२ अक्षरको हुन्छ (0-9, a-f) · The App Secret is 32 characters (0-9, a-f).');
        }
        Settings::set('fb_login_app_secret_enc', SecretBox::seal($secret, 'fblogin'), 'string', 'security', false);
    }

    public static function configured(): bool
    {
        return self::appId() !== '' && self::appSecret() !== '';
    }

    public static function on(): bool
    {
        try {
            return Settings::getBool('fb_login_on', false) && self::configured();
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function ver(): string
    {
        $v = trim(Settings::getString('fb_login_graph_ver', 'v21.0'));
        return preg_match('/^v\d{1,2}\.\d$/', $v) === 1 ? $v : 'v21.0';
    }

    /** The exact callback to paste into Facebook Login -> Valid OAuth Redirect URIs. */
    public static function redirectUri(): string
    {
        $base = rtrim(Settings::getString('fb_login_base', ''), '/');
        if (preg_match('#^https://[a-z0-9.-]+$#i', $base) !== 1) {
            $base = rtrim((string) (defined('APP_URL') ? APP_URL : ''), '/');
        }
        return $base . '/api/fb-login.php';
    }

    /** A same-site path to come back to ('/' when it is anything else). */
    public static function safeBack(string $back): string
    {
        $back = trim($back);
        if ($back === '' || $back[0] !== '/' || str_starts_with($back, '//') || str_contains($back, '\\')
            || preg_match('/[\x00-\x1f]/', $back) === 1 || strlen($back) > 300) {
            return '/';
        }
        // never carry an old fb= marker back
        $back = preg_replace('/([?&])fb=[a-z]+&?/', '$1', $back) ?? $back;
        return rtrim($back, '?&') ?: '/';
    }

    /** The Facebook dialog URL for a new attempt (state kept in this session). */
    public static function start(string $back): string
    {
        if (!self::on()) {
            throw new RuntimeException('Facebook login is off.');
        }
        $state = bin2hex(random_bytes(16));
        $_SESSION[self::SESSION_KEY] = ['state' => $state, 'at' => time(), 'back' => self::safeBack($back)];
        return 'https://www.facebook.com/' . self::ver() . '/dialog/oauth?' . http_build_query([
            'client_id' => self::appId(), 'redirect_uri' => self::redirectUri(), 'state' => $state,
            'response_type' => 'code', 'scope' => 'public_profile',
        ]);
    }

    /** @return array{http: int, json: array<string, mixed>} */
    private static function get(string $url): array
    {
        if (self::$httpHook !== null) {
            return (self::$httpHook)($url);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false]);
        $raw  = (string) curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode($raw, true);
        return ['http' => $http, 'json' => is_array($j) ? $j : []];
    }

    /**
     * The callback: check the state (this session, once, 10 minutes), swap the code for a token,
     * read the NAME, keep it in the session for the next proven sign-in. Returns the back path.
     *
     * @throws RuntimeException with a safe message
     */
    public static function callback(string $code, string $state): string
    {
        $s = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);   // single use, whatever happens next
        if (!is_array($s) || !is_string($s['state'] ?? null) || $state === '' || !hash_equals($s['state'], $state)
            || (int) ($s['at'] ?? 0) < time() - self::STATE_TTL) {
            throw new RuntimeException('Facebook sign-in expired - try again.');
        }
        $back = self::safeBack((string) ($s['back'] ?? '/'));
        if (!self::on() || $code === '' || strlen($code) > 2000) {
            throw new RuntimeException('Facebook login is off.');
        }
        $g = 'https://graph.facebook.com/' . self::ver();
        $t = self::get($g . '/oauth/access_token?' . http_build_query([
            'client_id' => self::appId(), 'redirect_uri' => self::redirectUri(),
            'client_secret' => self::appSecret(), 'code' => $code,
        ]));
        $token = (string) ($t['json']['access_token'] ?? '');
        if ($t['http'] !== 200 || $token === '') {
            Logger::warning('Facebook login: code exchange refused', ['http' => $t['http'], 'err' => mb_substr((string) ($t['json']['error']['message'] ?? ''), 0, 160)]);
            throw new RuntimeException('Facebook did not confirm - try again.');
        }
        $me = self::get($g . '/me?' . http_build_query([
            'fields' => 'name', 'access_token' => $token,
            'appsecret_proof' => hash_hmac('sha256', $token, self::appSecret()),
        ]));
        $name = self::cleanName((string) ($me['json']['name'] ?? ''));
        if ($me['http'] !== 200 || $name === '') {
            throw new RuntimeException('Facebook did not share a name.');
        }
        $_SESSION[self::NAME_KEY] = ['name' => $name, 'at' => time()];
        Logger::info('Facebook login: name received (not stored)', [], 'otp');
        return $back;
    }

    /** Letters, marks, spaces, dot, apostrophe, hyphen; 2..80 characters; else ''. */
    public static function cleanName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{M}\s.\'-]/u', '', $name) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $len = mb_strlen($name);
        return $len >= 2 && $len <= 80 ? $name : '';
    }

    /** The name waiting for the next proven sign-in in this session ('' = none). */
    public static function pendingName(): string
    {
        $p = $_SESSION[self::NAME_KEY] ?? null;
        return is_array($p) && (int) ($p['at'] ?? 0) > time() - self::NAME_TTL ? (string) ($p['name'] ?? '') : '';
    }
}
