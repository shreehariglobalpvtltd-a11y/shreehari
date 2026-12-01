<?php
/**
 * =====================================================================
 *  includes/payjourney.php — PayJourney (pj1, 1 Dec 2026)
 *
 *  Owner (1 Dec, Nepali): "AiSensy ma payment garda jasto animation -
 *  mobile ra computer dubai, ICICI Bank (India) ra Global IME Bank (Nepal)".
 *
 *  The full-screen pay journey (assets/js/payjourney.js + assets/css/
 *  payjourney.css) drawn on top of PaySheet: opening the bank's secure page
 *  → confirming (coin) → green receipt with a countdown / held / failed;
 *  on a computer a two-panel card (summary left), on a phone one panel.
 *
 *  Switch: pay_journey_on (default 0). Off = nothing is printed, the pay
 *  page is exactly as before. Display only: it decorates window.PaySheet
 *  (whose methods still run first) and never marks money paid. Card
 *  numbers and the bank's OTP are typed only on the bank's own page.
 *
 *  Use (after PaySheet::js()):  echo PayJourney::tags([...context...]);
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PayJourney
{
    /** The bank / network profiles the journey can name (text only, no logos). */
    public const BANKS = ['icici', 'gibl', 'np', 'upi'];

    private function __construct() {}

    public static function on(): bool
    {
        return Settings::getBool('pay_journey_on', false);
    }

    /** Which bank the journey names for a sale: India = ICICI, Nepal = the Nepal QR (Fonepay)
     *  until a Global IME gateway adapter exists (pay_journey_np_bank = gibl names Global IME). */
    public static function bankFor(string $cur): string
    {
        if ($cur !== 'NPR') {
            return 'icici';
        }
        $np = (string) Settings::get('pay_journey_np_bank', 'np');
        return in_array($np, self::BANKS, true) ? $np : 'np';
    }

    /**
     * The inline CSS + JS + the page's context.
     * $ctx: amount (float), cur ('INR'|'NPR'), pnr, route, date, merchant, brand, home, bank, demo (bool)
     */
    public static function tags(array $ctx = []): string
    {
        $cur = ($ctx['cur'] ?? 'INR') === 'NPR' ? 'NPR' : 'INR';
        $bank = in_array((string) ($ctx['bank'] ?? ''), self::BANKS, true) ? (string) $ctx['bank'] : self::bankFor($cur);
        $cfg = [
            'amount'   => round((float) ($ctx['amount'] ?? 0), 2),
            'cur'      => $cur,
            'pnr'      => self::clip((string) ($ctx['pnr'] ?? ''), 40),
            'route'    => self::clip((string) ($ctx['route'] ?? ''), 80),
            'date'     => self::clip((string) ($ctx['date'] ?? ''), 40),
            'merchant' => self::clip((string) ($ctx['merchant'] ?? 'S Hari Global Pvt Ltd'), 80),
            'brand'    => self::clip((string) ($ctx['brand'] ?? 'S HARI GLOBAL'), 40),
            'home'     => self::safePath((string) ($ctx['home'] ?? '/')),
            'bank'     => $bank,
            'demo'     => !empty($ctx['demo']),
        ];
        $css = self::asset('/assets/css/payjourney.css');
        $js  = self::asset('/assets/js/payjourney.js');
        if ($css === '' || $js === '') {
            return '';   // a missing file never breaks the pay page
        }
        $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return "\n<style id=\"pj-css\">\n" . $css . "\n</style>\n<script>window.SHG_PJ=" . $json . ";</script>\n<script id=\"pj-js\">\n" . $js . "\n</script>\n";
    }

    private static function asset(string $rel): string
    {
        $f = ROOT_PATH . $rel;
        $s = is_file($f) ? (string) file_get_contents($f) : '';
        /* never let the file close our own tag early */
        return str_ireplace(['</script', '</style'], ['<\/script', '<\/style'], $s);
    }

    private static function clip(string $s, int $n): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        return mb_substr($s, 0, $n);
    }

    /** Only a same-site path (no scheme, no //host). */
    private static function safePath(string $p): string
    {
        return (preg_match('~^/(?!/)[^\s\\\\]*$~', $p) === 1) ? $p : '/';
    }
}
