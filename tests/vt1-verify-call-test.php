<?php
/**
 * =====================================================================
 *  vt1 (3 Dec 2026) — the "Contact the office" Call link on verify-ticket.php
 *
 *  Settings::companyFor() gives the raw nepal_phone line for a Nepal sale
 *  ("+977 97179 80844 / 98257 88450"). The page used to strip every
 *  non-digit, gluing both numbers into one 23-digit tel: nobody could dial.
 *  Now the link dials the FIRST number (CounterDesk::firstDial); the text
 *  still shows the whole line; an India ticket with one number keeps the
 *  very same link (with two it was glued the same way: now the first).
 *
 *  HTTP test against a running dev server, shari_test only. One booking is
 *  borrowed (its entity flipped for a moment) and every setting touched is
 *  put back, also on a fatal error.
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/vt1-verify-call-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
require_once INCLUDE_PATH . '/ticket.php';
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function fetchPage(string $url): array {
    Database::run("DELETE FROM rate_limits WHERE bucket = 'ticket_verify'");
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*']);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $body];
}
/** the footer link and the JS fallback number, as the page printed them */
function callLink(string $html): array {
    $foot = preg_match('~Contact the office: <a href="tel:([^"]*)">([^<]*)</a>~', $html, $m) === 1 ? [$m[1], html_entity_decode($m[2], ENT_QUOTES, 'UTF-8')] : [null, null];
    $js   = preg_match('~var tel = ("[^"]*"), telTxt~', $html, $j) === 1 ? json_decode($j[1]) : null;
    return [$foot[0], $foot[1], $js];
}
function setStr(string $k, string $v): void { Settings::set($k, $v, 'string', 'company', true); Settings::flush(); }

$KEYS  = ['nepal_company', 'nepal_phone', 'company_phone'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }

$bk = Database::fetch("SELECT b.id, b.pnr, b.entity FROM bookings b JOIN tickets t ON t.booking_id = b.id
                        WHERE b.pnr IS NOT NULL AND b.pnr <> '' ORDER BY b.id DESC LIMIT 1");
$restore = static function () use ($saved, $bk): void {
    try {
        foreach ($saved as $k => $row) {
            if ($row === null) {
                Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
            } else {
                Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
            }
        }
        if ($bk !== null) {
            Database::run('UPDATE bookings SET entity = :e WHERE id = :i', ['e' => $bk['entity'], 'i' => $bk['id']]);
        }
        Database::run("DELETE FROM rate_limits WHERE bucket = 'ticket_verify'");
        Settings::flush();
    } catch (Throwable $e) {
    }
};
register_shutdown_function($restore);

echo "\n=== vt1 verify-ticket Call link ($BASE) ===\n\n";
check('a booking with a ticket exists to borrow', $bk !== null);
if ($bk === null) { exit(1); }
$url = $BASE . '/verify-ticket.php?pnr=' . urlencode((string) $bk['pnr']) . '&k=' . Ticket::downloadToken((string) $bk['pnr']);

try {
    echo "-- Nepal sale, nepal_phone holds two numbers --\n";
    setStr('nepal_company', 'vt1 Test Nepal Pvt Ltd');
    setStr('nepal_phone', '+977 97179 80844 / 98257 88450');
    Database::run("UPDATE bookings SET entity = 'NP' WHERE id = :i", ['i' => $bk['id']]);
    [$c, $h] = fetchPage($url);
    [$href, $txt, $js] = callLink($h);
    check('page 200 for the ticket owner (key)', $c === 200, (string) $c);
    check('the page names the Nepal company (the NP issuer path really ran)', str_contains($h, 'vt1 Test Nepal Pvt Ltd'));
    check('Call link dials the FIRST number only', $href === '+9779717980844', (string) $href);
    check('no glued 23-digit number anywhere', !str_contains($h, '97797179808449825788450'));
    check('link text still shows both numbers', $txt === '+977 97179 80844 / 98257 88450', (string) $txt);
    check('JS fallback "Please call" uses the same number', $js === '+9779717980844', var_export($js, true));

    echo "-- Nepal sale, second number first in the line, no spaces --\n";
    setStr('nepal_phone', '9825788450, +977-9717980844');
    [, $h] = fetchPage($url);
    [$href] = callLink($h);
    check('a bare 10-digit Nepali mobile gets 977', $href === '+9779825788450', (string) $href);

    echo "-- Nepal sale, no real number in the line --\n";
    setStr('nepal_phone', 'ask at the counter');
    [, $h] = fetchPage($url);
    [$href] = callLink($h);
    check('no number = the old digits-only form (empty), no crash', $href === '', var_export($href, true));

    echo "-- India sale: one number = the very same link as before; two numbers = the first (it was glued too) --\n";
    Database::run("UPDATE bookings SET entity = 'IN' WHERE id = :i", ['i' => $bk['id']]);
    foreach (['+91 91048 01507', '+919104801507', '+91 91048 01507 / +91 97264 01507'] as $ph) {
        setStr('company_phone', $ph);
        [$c, $h] = fetchPage($url);
        [$href, $txt] = callLink($h);
        $first = (string) (preg_split('#\s*/\s*#', $ph)[0]);
        $old   = (string) preg_replace('/[^0-9+]/', '', $first);
        check("India '$ph' -> $old", $c === 200 && $href === $old, (string) $href);
    }
} finally {
    $restore();
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
