<?php
/**
 * =====================================================================
 *  tests/pj1-pay-journey-test.php — the full-screen pay journey (pj1, 1 Dec 2026)
 *
 *   A the switch: pay_journey_on defaults OFF; the helper prints nothing extra unless asked
 *   B tags(): the page context is JSON-escaped (no </script> break-out), home is a same-site path,
 *     the bank profile follows the currency (India ICICI, Nepal QR / Global IME by setting)
 *   C the hook: smartpay.php prints it AFTER PaySheet::js() and only behind PayJourney::on()
 *   D the layer is display only: no input fields (card / OTP live on the bank's page), no network
 *     call of its own, PaySheet's own method always runs first, reduced motion honoured
 *   E the demo lab: super admin only, CSRF, audited, stamped DEMO
 *   F (with the local server, SHG_PJ_URL, default http://localhost:8994) the real pay page:
 *     switch off = no journey on the page, switch on = the journey is there
 *
 *   php -c .claude/php-dev.ini tests/pj1-pay-journey-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/payjourney.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$keep = [];
function setKeep(string $k, ?string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
    if ($v === null) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); } else { Settings::set($k, $v, $t, 'payments', false); }
    Settings::flush();
}
register_shutdown_function(static function () use (&$keep): void {
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
        else { Settings::set($k, (string) $row['svalue'], (string) ($row['stype'] ?? 'string'), 'payments', false); }
    }
    Settings::flush();
});

/* ---------- A the switch ---------- */
setKeep('pay_journey_on', null);
check('A pay_journey_on is OFF when the setting does not exist', PayJourney::on() === false);
setKeep('pay_journey_on', '1', 'bool');
check('A ... and ON when the owner turns it on', PayJourney::on() === true);
setKeep('pay_journey_on', '0', 'bool');

/* ---------- B tags() ---------- */
$h = PayJourney::tags(['amount' => 1234.5, 'cur' => 'INR', 'pnr' => 'SHG-2026-00001', 'route' => '</script><script>alert(1)</script>', 'home' => '//evil.example/x']);
check('B tags() prints the style, the context and the script', str_contains($h, '<style id="pj-css">') && str_contains($h, 'window.SHG_PJ=') && str_contains($h, '<script id="pj-js">'));
check('B a hostile route cannot close the script tag (JSON hex-escaped)', !str_contains($h, '</script><script>alert(1)') && str_contains($h, '</script>'));
preg_match('/window\.SHG_PJ=(\{.*?\});<\/script>/s', $h, $m);
$cfg = json_decode((string) ($m[1] ?? ''), true) ?: [];
check('B home that is not a same-site path falls back to /', ($cfg['home'] ?? '') === '/', json_encode($cfg['home'] ?? null));
check('B amount + PNR + currency reach the page', ($cfg['amount'] ?? 0) == 1234.5 && ($cfg['pnr'] ?? '') === 'SHG-2026-00001' && ($cfg['cur'] ?? '') === 'INR');
check('B an India sale names ICICI Bank', PayJourney::bankFor('INR') === 'icici' && ($cfg['bank'] ?? '') === 'icici');
setKeep('pay_journey_np_bank', null);
check('B a Nepal sale names the Nepal QR (Fonepay) by default', PayJourney::bankFor('NPR') === 'np');
setKeep('pay_journey_np_bank', 'gibl');
check('B ... and Global IME Bank when the owner picks it', PayJourney::bankFor('NPR') === 'gibl');
setKeep('pay_journey_np_bank', 'bogus');
check('B ... an unknown value falls back to the Nepal QR', PayJourney::bankFor('NPR') === 'np');
$h2 = PayJourney::tags(['cur' => 'NPR', 'demo' => true, 'bank' => 'nope']);
check('B the demo flag + an unknown bank key are handled', str_contains($h2, '"demo":true') && str_contains($h2, '"bank":"np"'));

/* ---------- C the hook ---------- */
$sp = (string) file_get_contents($ROOT . '/smartpay.php');
$iJs = strpos($sp, '<?= PaySheet::js() ?>');
$iPj = strpos($sp, 'PayJourney::tags(');
check('C smartpay.php prints the journey after PaySheet::js()', $iJs !== false && $iPj !== false && $iPj > $iJs);
check('C ... only behind PayJourney::on()', (bool) preg_match('/if \(\$booking !== null && PayJourney::on\(\)\) \{\s*echo PayJourney::tags\(/', $sp));
check('C ... the trip route / date only for the booking owner', str_contains($sp, "'route' => \$owns && \$leg") && str_contains($sp, "'date' => \$owns && \$leg"));

check('C pj5 the pay page keeps the chosen language in the shg_lang cookie too (path /, Lax, Secure on https), one of ne / hi / en only',
    str_contains($sp, "document.cookie = 'shg_lang=' + l + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : '')")
    && str_contains($sp, 'if (!LANGS[l]) return;') && str_contains($sp, 'shg_lang=(ne|hi|en)'));
check('C pj5 ... and reads the cookie only when this browser stored no language here', (bool) preg_match("/localStorage\.getItem\('shg:lang'\) \|\| '';[^
]*
\s*if \(!LANGS\[lang\]\) \{ var lm = /", $sp));

/* ---------- D the layer is display only ---------- */
$js  = (string) file_get_contents($ROOT . '/assets/js/payjourney.js');
$css = (string) file_get_contents($ROOT . '/assets/css/payjourney.css');
check('D no input / form fields in the journey (card + OTP only on the bank page)', !preg_match('/<(input|form|textarea|select)\b/i', $js));
check('D no network call of its own (fetch / XHR / sendBeacon) - it only shows what PaySheet was told', !preg_match('/\b(fetch|XMLHttpRequest|sendBeacon)\s*\(/', $js));
check('D PaySheet.success runs FIRST, then the journey', (bool) preg_match('/orig\.success\.call\(P, mine\);.*?success\(shown\);/s', $js) && strpos($js, 'orig.success.call(P, mine)') < strpos($js, 'success(shown);'));
check('D pj2 a bank is named only when the money came through it (back from the bank page / the PaySheet trust line)', str_contains($js, "if (!shown.bank && (fromBank || o.trust)) shown.bank = fromBank || 'icici';")
    && str_contains($js, "function named(o) { return (o && o.bank) || (CFG.demo ? CFG.bank : ''); }"));
check('D pj2 an office-confirmed payment (UTR / QR) gets the neutral receipt: no "paid via" bank, no "confirmed by the bank"', str_contains($js, "t(named(o) ? 'rcNote' : 'rcNoteN')")
    && str_contains($js, "(o.via || named(o) ? '<dt>'") && str_contains($js, "b ? t('foot', { bank: bankName(b) }) : t('footN')"));
check('D pj2 the neutral lines exist in all three languages', substr_count($js, 'rcNoteN:') === 3 && substr_count($js, 'lockN:') === 3 && substr_count($js, 'footN:') === 3);
check('D PaySheet.held / fail run first too', str_contains($js, 'var r = orig.held.apply(P, arguments); held(') && str_contains($js, 'var r = orig.fail.apply(P, arguments); fail('));
check('D the UPI / QR / office-check sheets stay PaySheet\'s (no confirming layer over them)', str_contains($js, "m !== 'verify' && o && !o.qr && !o.apps && !o.again && !o.other"));
check('D a held / success is never replaced by a fail', str_contains($js, "if (state === 'ok' || state === 'held') return;"));
check('D reduced motion: JS and CSS both honour it', str_contains($js, 'prefers-reduced-motion: reduce') && str_contains($css, '@media (prefers-reduced-motion:reduce)'));
check('D p1 a second tap while the bank page is opening does nothing (one bank payment, not two)', preg_match("/if \(state === 'open' \|\| state === 'bank'\) return;\s+opening\(a\.href/", $js) === 1);
check('D the bank link opens in the same tab only (new-tab / modifier clicks untouched)', str_contains($js, "a.target === '_blank'") && str_contains($js, 'e.metaKey || e.ctrlKey'));
check('D a vibration only after the customer touched the page', str_contains($js, 'userActivation'));
check('D two-panel layout on a computer, one panel on a phone', str_contains($css, '@media (min-width:860px)') && str_contains($css, 'env(safe-area-inset-bottom)'));
check('D no outside assets (images / fonts / libraries)', !preg_match('/url\((?!"data:)|@import|https?:\/\//', preg_replace('/url\("data:[^"]*"\)/', '', $css) ?? '') && !preg_match('/https?:\/\//', preg_replace('/\/\*.*?\*\//s', '', $js) ?? ''));
check('D Nepali first: the default language is ne', str_contains($js, "return T[l] ? l : 'ne';"));
check('D small: JS < 36 KB (Nepali / Hindi text is 3 bytes a letter), CSS < 20 KB', strlen($js) < 36864 && strlen($css) < 20480, strlen($js) . ' / ' . strlen($css));
check('D pj3 the green grows out of the tick: one small disc scaled on the GPU, sized from the real layout', str_contains($css, '.pj-wash.go{transform:scale(var(--pj-s,34))}') && str_contains($js, "w.style.setProperty('--pj-s'") && str_contains($css, 'will-change:transform'));
check('D pj3 the amount counts up big on success, and is simply there with reduced motion', str_contains($js, 'countUp(el.pjBig') && str_contains($js, "if (reduce || !(to > 0) || !window.requestAnimationFrame) { node.textContent = money(to, c); return; }"));
check('D pj3 confirming shows a progress arc, a changing line and the seconds; it stops when the bank is slow', str_contains($css, '.pj-ring .ar{') && substr_count($js, "h1: '") === 3 && str_contains($js, "clearInterval(slowT); slowT = 0; el.pjCd.textContent = '';"));
check('D pj3 the top line fills while the bank page opens and drains with the ticket countdown', str_contains($js, 'bar(o.wait || 2200);') && str_contains($js, 'bar(n * 1000, true);') && str_contains($css, '.pj-top.drain{transform:scaleX(0)}'));
check('D pj3 "did not go through" offers the retry and "pay another way"', str_contains($js, "t(o.retry ? 'otherWay' : 'close')") && substr_count($js, 'otherWay:') === 3);
check('D pj3 every new motion is switched off with reduced motion', str_contains($css, '.pj-wash,.pj-top,') && str_contains($css, '.pj-sparks{display:none}') && str_contains($js, 'if (!ms || reduce) return;'));
check('D pj3 still transform / opacity only: no width / height / top / left animated', !preg_match('/@keyframes[^{]+\{[^}]*\{[^}]*(width|height|top|left|margin|padding)\s*:/', $css));

/* ---------- E the demo lab ---------- */
$lab = (string) file_get_contents($ROOT . '/admin/pay-journey.php');
check('E the demo lab is super admin only', str_contains($lab, "if (!Auth::isSuperadmin()) {\n    http_response_code(403);"));
check('E ... saves only with CSRF and writes an audit row', str_contains($lab, 'Security::verifyCsrf()') && str_contains($lab, "Logger::audit('payjourney.switch'"));
check('E ... every screen is stamped DEMO', str_contains($lab, "'demo' => true"));

/* ---------- F the real pay page (local server) ---------- */
$base = rtrim((string) (getenv('SHG_PJ_URL') ?: 'http://localhost:8994'), '/');
$get = static function (string $url): string {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 20]);
    $b = curl_exec($c); curl_close($c);
    return is_string($b) ? $b : '';
};
$bk = Database::fetch("SELECT pnr FROM bookings WHERE status = 'pending' AND pnr LIKE 'SHG-%' ORDER BY id DESC LIMIT 1");
$up = @fsockopen(parse_url($base, PHP_URL_HOST) ?: 'localhost', (int) (parse_url($base, PHP_URL_PORT) ?: 80), $en, $es, 2);
if ($up === false || $bk === null) {
    echo "  SKIP  F (no local server at $base or no pending booking)\n";
} else {
    fclose($up);
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'smartpay%' OR bucket LIKE 'pay_%'");
    $pnr = (string) $bk['pnr'];
    $url = $base . '/smartpay.php?pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode(Ticket::downloadToken($pnr)) . '&pg=fail';
    setKeep('pay_journey_on', '0', 'bool');
    $off = $get($url);
    setKeep('pay_journey_on', '1', 'bool');
    $on = $get($url);
    setKeep('pay_journey_on', '0', 'bool');
    check('F switch off: the pay page has no journey', $off !== '' && str_contains($off, 'ps-css') && !str_contains($off, 'pj-js'), substr(strip_tags($off), 0, 120));
    check('F switch on: the pay page carries the journey after the sheet', str_contains($on, 'pj-js') && strpos($on, 'pj-js') > strpos($on, 'window.PaySheet = api'));
    check('F ... with the booking\'s own PNR and amount', str_contains($on, '"pnr":"' . $pnr . '"'));
}

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
