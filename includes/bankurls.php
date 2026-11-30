<?php
/**
 * =====================================================================
 *  includes/bankurls.php — BankUrls: every address a bank or payment
 *  provider must be given, as full https:// URLs (30 Nov 2026, bank1).
 *
 *  Payment Management shows them in one card "🔐 बैंकलाई दिने HTTPS ठेगाना ·
 *  Bank URLs" with copy buttons. Why it matters: nginx answers http:// (and
 *  the .in host without www) with a 301. A browser follows that; a bank's
 *  server posting a webhook usually does not (or turns the POST into a GET),
 *  so the payment notice is lost without a trace. The bank must be given
 *  EXACTLY the https://www. address below.
 *
 *  https() never returns an http:// URL: a base still on http (a local copy,
 *  or a config typo) is shown upgraded AND flagged red (base_ok = false), so
 *  the owner sees the problem instead of copying a wrong address.
 *
 *  Read-only: nothing here changes a setting or the server.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class BankUrls
{
    /** The URL with an https scheme ('' stays ''; a scheme-less //host/path or host/path gets https://). */
    public static function https(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1) {
            return (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', 'https://', $url);
        }
        return 'https://' . ltrim($url, '/');
    }

    public static function isHttps(string $url): bool
    {
        return stripos(trim($url), 'https://') === 0;
    }

    /** The customer site's base (APP_URL) is https. */
    public static function baseOk(): bool
    {
        return self::isHttps((string) (defined('APP_URL') ? APP_URL : ''));
    }

    /**
     * Every bank / provider address.
     *
     * @return list<array{key:string, label:string, url:string, raw:string, ok:bool, host:string, note:string}>
     *         url = always https; raw = as the code builds it today; ok = raw was already https
     */
    public static function all(): array
    {
        $rows = [];
        $add = static function (string $key, string $label, string $raw, string $note) use (&$rows): void {
            $url = self::https($raw);
            $rows[] = [
                'key'   => $key,
                'label' => $label,
                'url'   => $url,
                'raw'   => $raw,
                'ok'    => self::isHttps($raw),
                'host'  => strtolower((string) parse_url($url, PHP_URL_HOST)),
                'note'  => $note,
            ];
        };

        $hook = '';
        try {
            if (!class_exists('BankApi') && is_file(__DIR__ . '/bankapi.php')) {
                require_once __DIR__ . '/bankapi.php';
            }
            $hook = class_exists('BankApi') ? BankApi::webhookUrl() : appUrl('payment/bank-webhook.php');
        } catch (Throwable $e) {
            $hook = appUrl('payment/bank-webhook.php');
        }
        $add('bank_webhook', '🇮🇳 बैंक API webhook · India bank API webhook (POST)', $hook,
            'बैंकको API / UPI collect सेटअपमा "Callback / Webhook URL" मा यही राख्नुहोस् · paste as the callback / webhook URL');

        /* ICICI PG: the live payment/icici_config.php (not in git) defines these; elsewhere the same paths on APP_URL */
        $ret = defined('PAYMENT_RETURN_URL') ? (string) constant('PAYMENT_RETURN_URL') : appUrl('payment/payment_return.php');
        $wh  = defined('PAYMENT_WEBHOOK_URL') ? (string) constant('PAYMENT_WEBHOOK_URL') : appUrl('payment/payment_webhook.php');
        $add('icici_return', '🏦 ICICI PG return URL', $ret, 'ICICI merchant portal → Return URL (ग्राहक यहीँ फर्किन्छ · the customer comes back here)');
        $add('icici_webhook', '🏦 ICICI PG webhook / notify URL', $wh, 'ICICI merchant portal → Webhook / S2S notify URL (POST)');

        $oauth = '';
        try {
            if (!class_exists('GoogleOAuth') && is_file(__DIR__ . '/googleoauth.php')) {
                require_once __DIR__ . '/googleoauth.php';
            }
            $oauth = class_exists('GoogleOAuth') ? GoogleOAuth::redirectUri() : '';
        } catch (Throwable $e) {
            $oauth = '';
        }
        if ($oauth !== '') {
            $add('google_oauth', '📧 Google login (bank Gmail) redirect URI', $oauth,
                'Google Cloud → OAuth client → Authorized redirect URIs (staff domain)');
        }
        return $rows;
    }
}
