<?php
/**
 * =====================================================================
 *  Shared helper functions
 *
 *  Small, dependency-free utilities used across the API, the admin
 *  panel and the PDF/ticket generators.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}


/* =====================================================================
 *  Money
 * ===================================================================== */

/**
 * Indian-format rupee string: ₹1,23,456
 */
function inr(float|int|string $amount): string
{
    return '₹' . indianNumber((float) $amount);
}

/**
 * Indian digit grouping (last three, then pairs) — 1234567 -> 12,34,567
 */
function indianNumber(float $amount, int $decimals = 0): string
{
    $negative = $amount < 0;
    $amount   = abs($amount);

    $fixed = number_format($amount, $decimals, '.', '');
    [$whole, $fraction] = array_pad(explode('.', $fixed), 2, '');

    if (strlen($whole) > 3) {
        $lastThree = substr($whole, -3);
        $rest      = substr($whole, 0, -3);
        $rest      = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) ?? $rest;
        $whole     = $rest . ',' . $lastThree;
    }

    $out = $whole . ($decimals > 0 && $fraction !== '' ? '.' . $fraction : '');

    return ($negative ? '-' : '') . $out;
}

/**
 * Approximate NPR equivalent using the configured peg.
 */
function nprEstimate(float|int $inrAmount): float
{
    $peg = Settings::getFloat('npr_per_inr', NPR_PER_INR);
    return round(((float) $inrAmount) * $peg);
}

/**
 * Round to whole rupees the way the front end does.
 */
function money(float|int|string $amount): float
{
    return round((float) $amount, 2);
}


/* =====================================================================
 *  Dates
 * ===================================================================== */

function todayISO(): string
{
    return date('Y-m-d');
}

function addDaysISO(string $iso, int $days): string
{
    // 18 Sep 2026: a negative count used to become '+-1 days', which PHP reads as +1.
    $ts = strtotime($iso . ' ' . ($days < 0 ? '-' : '+') . abs($days) . ' days');
    return $ts === false ? $iso : date('Y-m-d', $ts);
}

/**
 * The window of travel dates that may be sold right now.
 *
 * The service is inaugurated on 2 Sep 2026 (puja + udghatan), so no seat
 * may be sold for an earlier travel date; and sales stay within a rolling
 * horizon so the office is never committed further ahead than the fleet
 * plan. Both ends are settings-driven (booking_open_from,
 * booking_horizon_days) so the owner can widen them without a deploy.
 *
 * @return array{from: string, to: string} inclusive ISO date bounds
 */
function bookingWindow(): array
{
    $openFrom = Settings::getString('booking_open_from', '2026-09-02');
    if (!Security::isValidDate($openFrom)) {
        $openFrom = '2026-09-02';
    }
    $horizon = max(1, Settings::getInt('booking_horizon_days', 30));

    $from = max(todayISO(), $openFrom);
    return ['from' => $from, 'to' => addDaysISO($from, $horizon)];
}

/**
 * Human date: Mon, 3 Aug 2026
 */
function formatDate(?string $iso, string $format = 'D, j M Y'): string
{
    if ($iso === null || $iso === '' || $iso === '0000-00-00') {
        return '';
    }
    $ts = strtotime($iso);
    return $ts === false ? '' : date($format, $ts);
}

/**
 * Human time from a TIME column: 11:00:00 -> 11:00 AM
 */
function formatTime(?string $time, string $format = 'g:i A'): string
{
    if ($time === null || $time === '') {
        return '';
    }
    $ts = strtotime('1970-01-01 ' . $time);
    return $ts === false ? '' : date($format, $ts);
}

/**
 * Whole hours between now and a departure datetime. Negative once the
 * bus has left — the refund calculator relies on that sign.
 */
function hoursUntil(string $dateIso, string $time = '00:00:00'): float
{
    $target = strtotime($dateIso . ' ' . $time);
    if ($target === false) {
        return 0.0;
    }
    return ($target - time()) / 3600;
}

/**
 * "2 hours ago" style relative label for admin lists.
 */
function timeAgo(string $datetime): string
{
    $ts = strtotime($datetime);
    if ($ts === false) {
        return '';
    }

    $diff = time() - $ts;

    if ($diff < 60)     return 'just now';
    if ($diff < 3600)   return (int) ($diff / 60) . 'm ago';
    if ($diff < 86400)  return (int) ($diff / 3600) . 'h ago';
    if ($diff < 604800) return (int) ($diff / 86400) . 'd ago';

    return date('j M Y', $ts);
}


/* =====================================================================
 *  Identifiers
 * ===================================================================== */

/**
 * PNR in the original format: SHG-<ROUTECODE>-<base36 ts>-<4 random>
 *
 * Kept byte-compatible with tickets already issued by the single-file
 * build so old references still validate.
 */
function generatePnr(string $routeCode = 'R'): string
{
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $routeCode) ?: 'R');
    $code = substr($code, 0, 6);

    $stamp  = strtoupper(base_convert((string) time(), 10, 36));
    $random = randomChars(4);

    return PNR_PREFIX . '-' . $code . '-' . $stamp . '-' . $random;
}

/**
 * The next sequential, human-readable ticket number: SHG-<YEAR>-<00001>.
 *
 * MUST be called inside an open transaction (Booking::create wraps the whole
 * booking insert). The SELECT ... FOR UPDATE locks that year's counter row so
 * two simultaneous checkouts can never be handed the same number, and because
 * the increment shares the booking's transaction there are no gaps when a
 * booking rolls back. The counter resets on the first booking of a new year.
 *
 * Resilience: if the `pnr_counters` table has not been migrated yet (or the
 * counter is momentarily unavailable) this NEVER blocks a booking — it falls
 * back to the legacy unique PNR so checkout keeps working until the one-time
 * migration (database/upgrade-2026-08-ticketno-official.sql) is applied.
 */
function nextTicketNo(string $routeCode = 'R'): string
{
    $yr = (int) date('Y');

    try {
        $rows = Database::fetchForUpdate('SELECT seq FROM pnr_counters WHERE yr = :y', ['y' => $yr]);

        if ($rows === []) {
            // First booking of the year — seed the row, then lock it.
            Database::insertIgnore('pnr_counters', ['yr' => $yr, 'seq' => 0]);
            $rows = Database::fetchForUpdate('SELECT seq FROM pnr_counters WHERE yr = :y', ['y' => $yr]);
        }

        $seq = (int) ($rows[0]['seq'] ?? 0) + 1;
        Database::update('pnr_counters', ['seq' => $seq], 'yr = :y', ['y' => $yr]);

        return sprintf('%s-%d-%05d', PNR_PREFIX, $yr, $seq);
    } catch (Throwable $e) {
        Logger::warning('nextTicketNo fell back to legacy PNR', ['error' => $e->getMessage()]);
        return generatePnr($routeCode);
    }
}

/**
 * Unambiguous uppercase characters — no O/0 or I/1 confusion when a
 * passenger reads a PNR down the phone.
 */
function randomChars(int $length): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max      = strlen($alphabet) - 1;
    $out      = '';

    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, $max)];
    }

    return $out;
}

function generateTicketNumber(): string
{
    return 'TKT-' . date('ymd') . '-' . randomChars(6);
}

function generatePaymentRef(): string
{
    return 'PAY-' . date('ymd') . '-' . randomChars(6);
}

function generatePassengerRef(): string
{
    return 'PAX-' . date('ymd') . '-' . randomChars(6);
}

function generateSupportRef(): string
{
    return 'SUP-' . date('ymd') . '-' . randomChars(5);
}


/* =====================================================================
 *  Strings
 * ===================================================================== */

/**
 * Escape for HTML output. Short alias used throughout the templates.
 */
function e(mixed $value): string
{
    return Security::e($value);
}

function truncate(string $text, int $length = 100, string $suffix = '…'): string
{
    if (mb_strlen($text, 'UTF-8') <= $length) {
        return $text;
    }
    return rtrim(mb_substr($text, 0, $length, 'UTF-8')) . $suffix;
}

/**
 * Mask a phone number for public display: 98765 43210 -> 98765•••10
 */
function maskPhone(string $phone): string
{
    $digits = preg_replace('/\D/', '', $phone) ?? '';
    $length = strlen($digits);

    if ($length < 6) {
        return $digits;
    }

    return substr($digits, 0, 4) . str_repeat('•', max(2, $length - 6)) . substr($digits, -2);
}

/**
 * Normalise a phone number to digits, dropping a leading country code
 * so the same person is one row in `users` regardless of how they typed it.
 */
function normalisePhone(string $raw): string
{
    $digits = preg_replace('/\D/', '', $raw) ?? '';

    // 0091..., 91..., 977... prefixes
    if (str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $digits = substr($digits, 2);
    }
    if (strlen($digits) === 13 && str_starts_with($digits, '977')) {
        $digits = substr($digits, 3);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        $digits = substr($digits, 1);
    }

    return $digits;
}

/**
 * Is this phone a stand-in rather than a person's number?
 *
 * The desk stores 0000000000 for a walk-in who gave no mobile (booking.php),
 * so one "number" stands for every walk-in sold at the counter. A customer
 * ownership check that compares phones must never treat that value as proof:
 * until 8 Oct 2026 "+91 0000000000" (which normalises to the stored value)
 * opened, downloaded and could cancel every walk-in ticket by PNR. Short
 * strings and repeated-digit strings (1111111111, 9999999999) are the same
 * class of non-number — the same test GemVault::isPlaceholder applies.
 */
function isPlaceholderPhone(string $raw): bool
{
    $p = normalisePhone($raw);
    return strlen($p) < 10 || preg_match('/^(\d)\1+$/', $p) === 1;
}

/**
 * Decide the country of a phone number: 'IN', 'NP', or '' when unknown.
 *
 * India and Nepal share the same 10-digit mobile format, so the digits alone
 * cannot tell them apart — a bare 9812345678 is a valid number in BOTH. That
 * ambiguity is exactly why a ticket for a Nepali customer was being WhatsApped
 * to a stranger in India. An explicit picker value ('IN'/'NP') always wins;
 * otherwise a +91 / +977 (or 0091/00977) prefix the customer actually typed is
 * honoured. Everything else stays '' so the caller can fall back to the
 * account on file rather than guessing.
 */
function resolvePhoneCountry(string $explicit, string $rawPhone = ''): string
{
    $c = strtoupper(trim($explicit));
    if ($c === 'IN' || $c === 'NP') {
        return $c;
    }

    $rd = preg_replace('/\D/', '', $rawPhone) ?? '';
    if (str_starts_with($rd, '00')) {
        $rd = substr($rd, 2);
    }
    if (strlen($rd) >= 13 && str_starts_with($rd, '977')) {
        return 'NP';
    }
    if (strlen($rd) >= 12 && str_starts_with($rd, '91')) {
        return 'IN';
    }
    return '';
}

/**
 * The dialing code for a country ('NP' -> '977', 'IN' -> '91'), or '' when the
 * country is unknown. Kept separate from resolvePhoneCountry() so a stored
 * users.country_code ('977'/'91') and a picker value ('NP'/'IN') both map to
 * the one canonical prefix the notifier prepends.
 */
function countryDialCode(string $country): string
{
    $c = strtoupper(trim($country));
    return $c === 'NP' ? '977' : ($c === 'IN' ? '91' : '');
}


/* =====================================================================
 *  Arrays and JSON
 * ===================================================================== */

/**
 * fputcsv() with every optional argument spelled out. PHP 8.4 deprecates a
 * call that leaves $escape to its default (the default changes in 9.0), and
 * this app turns deprecations into exceptions outside production — so
 * every CSV export answered 500 on a PHP 8.4 machine. One place, one rule:
 * comma, double quote, backslash escape, \n line ending.
 *
 * @param resource            $out
 * @param array<int|string, mixed> $row
 */
function csv_put($out, array $row): int|false
{
    return fputcsv($out, $row, ',', '"', '\\', "\n");
}

/**
 * Decode a JSON column, always returning an array.
 *
 * @return array<mixed>
 */
function jsonColumn(mixed $raw, array $default = []): array
{
    if (is_array($raw)) {
        return $raw;
    }
    if (!is_string($raw) || $raw === '') {
        return $default;
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $default;
}

/**
 * Pull one column out of a row set.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<int, mixed>
 */
function pluck(array $rows, string $column): array
{
    return array_values(array_map(static fn(array $r): mixed => $r[$column] ?? null, $rows));
}

/**
 * Re-key a row set by one of its columns.
 *
 * @param array<int, array<string, mixed>> $rows
 * @return array<string|int, array<string, mixed>>
 */
function keyBy(array $rows, string $column): array
{
    $out = [];
    foreach ($rows as $row) {
        if (isset($row[$column])) {
            $out[$row[$column]] = $row;
        }
    }
    return $out;
}


/* =====================================================================
 *  Filesystem
 * ===================================================================== */

/**
 * Create a directory (recursively) if it is missing.
 */
function ensureDir(string $path): bool
{
    if (is_dir($path)) {
        return true;
    }
    return @mkdir($path, 0755, true) || is_dir($path);
}

/**
 * Human file size.
 */
function fileSizeLabel(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return round($bytes / 1048576, 2) . ' MB';
}


/* =====================================================================
 *  URLs
 * ===================================================================== */

function appUrl(string $path = ''): string
{
    return rtrim(APP_URL, '/') . '/' . ltrim($path, '/');
}

/**
 * Cache-busting asset URL based on file mtime, so a redeploy never
 * serves a stale CSS bundle from the browser cache.
 */
function asset(string $relativePath): string
{
    $relative = ltrim($relativePath, '/');
    $absolute = ROOT_PATH . '/' . $relative;
    $version  = is_file($absolute) ? (string) filemtime($absolute) : '1';

    return appUrl($relative) . '?v=' . $version;
}

/**
 * WhatsApp click-to-chat link. Works with no API account.
 */
function whatsappLink(string $phone, string $message = ''): string
{
    $number = preg_replace('/\D/', '', $phone) ?? '';
    $url    = 'https://wa.me/' . $number;

    if ($message !== '') {
        $url .= '?text=' . rawurlencode($message);
    }

    return $url;
}

/**
 * UPI deep link with the exact amount pre-filled.
 *
 * pg3-00 (30 Nov 2026): a second branch, OFF by default (upi_link_bankqr_on). Only when it is
 * switched on AND the ICICI eazypay QR text saved in upi_bankqr_template is unsigned and pays
 * this same VPA does the link copy the bank QR's merchant fields (upiLinkBankQr). Off - or any
 * template that does not fit - gives the link below, byte for byte the link of before
 * (tests/pg3-wave0-test.php compares it with a frozen copy).
 */
function upiLink(string $vpa, string $name, float $amount, string $note = ''): string
{
    $bank = upiLinkBankBranch($vpa, $amount, $note);
    if ($bank !== null) {
        return $bank;
    }

    return upiLinkPlain($vpa, $name, $amount, $note);
}

/**
 * The ordinary UPI link (pa, pn, am, cu, tn) - what upiLink() has always returned, and still
 * returns while upi_link_bankqr_on is off. admin/pay-linkcheck.php shows it next to the bank's QR.
 */
function upiLinkPlain(string $vpa, string $name, float $amount, string $note = ''): string
{
    $params = [
        'pa' => $vpa,
        'pn' => $name,
        'am' => number_format($amount, 2, '.', ''),
        'cu' => 'INR',
    ];

    if ($note !== '') {
        $params['tn'] = $note;
    }

    // UPI apps need a literal @ in the VPA; http_build_query encodes it
    // as %40 which GPay / PhonePe / Paytm cannot parse.
    $qs = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    return 'upi://pay?' . str_replace('%40', '@', $qs);
}

/**
 * pay1 (30 Nov 2026, owner: "sabai ticketing system .in ra .network eutai payment system page
 * follow garos"): THE customer link to a booking's payment page - pay.php, the URL the Meta
 * button, the printed ticket QR, the chalani and every WhatsApp bot line already carry. k (the
 * ticket's own key) only for the booking's own number / the owner's screens, never for a link
 * that may be passed on. $rel = '/pay.php?…' for in-app links (myPayBox accepts only "/").
 * Each caller checks pay_one_page_on itself; this helper decides nothing.
 */
function shg_pay_url(string $pnr, bool $key = false, bool $rel = false): string
{
    $pnr = strtoupper(trim($pnr));
    $q   = 'pay.php?pnr=' . rawurlencode($pnr);
    if ($key) {
        if (!class_exists('Ticket')) {
            require_once INCLUDE_PATH . '/ticket.php';
        }
        $q .= '&k=' . rawurlencode(Ticket::downloadToken($pnr));
    }
    return $rel ? '/' . $q : appUrl($q);
}

/**
 * pg3-00: the bank-field link while upi_link_bankqr_on is on, else null. Never throws: a
 * settings or template problem falls back to the ordinary link.
 *
 * The template is used only while it is the very text that was ON when the owner ticked the
 * real-fare test: UpiLinkCheck::setSwitch(true) keeps its sha256 in upi_bankqr_tested_sha. A
 * text changed afterwards (the page, or the generic Settings save) gives the ordinary link
 * until it is tested and switched on again.
 */
function upiLinkBankBranch(string $vpa, float $amount, string $note = ''): ?string
{
    try {
        if (!class_exists('Settings', false) || !Settings::getBool('upi_link_bankqr_on', false)) {
            return null;
        }
        $template = trim(Settings::getString('upi_bankqr_template', ''));
        $tested   = Settings::getString('upi_bankqr_tested_sha', '');
        if ($template === '' || $tested === '' || !hash_equals($tested, hash('sha256', $template))) {
            return null;
        }
        return upiLinkBankQr($template, $vpa, $amount, $note);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * pg3-00: a upi://pay link split into its parameters, in the order written. Each part is
 * ['key' => lower-case name, 'rawKey' => the name as written, 'raw' => the value as written
 * (still encoded), 'value' => the value decoded]. null when $uri is not a upi://pay link.
 *
 * @return list<array{key: string, rawKey: string, raw: string, value: string}>|null
 */
function upiQueryParts(string $uri): ?array
{
    $uri = trim(str_replace(["\r", "\n", "\t"], '', $uri));
    if (preg_match('~^upi://pay\?(.*)$~is', $uri, $m) !== 1) {
        return null;
    }
    $out = [];
    foreach (explode('&', $m[1]) as $pair) {
        if ($pair === '') {
            continue;
        }
        $eq  = strpos($pair, '=');
        $rk  = $eq === false ? $pair : substr($pair, 0, $eq);
        $rv  = $eq === false ? '' : substr($pair, $eq + 1);
        $out[] = ['key' => strtolower(rawurldecode($rk)), 'rawKey' => $rk, 'raw' => $rv, 'value' => urldecode($rv)];
    }
    return $out;
}

/**
 * pg3-00: why a bank QR text cannot be copied into a customer's link, or '' when it can be.
 * The guard that the QR pays our own VPA only holds when there is exactly ONE plain pa, so:
 *
 *   dup_key    a parameter written twice (pa=someone.else&...&pa=ours: most apps read the first)
 *   odd_key    a parameter name that is not plain letters / digits / _ (p%61= reads as pa)
 *   pa_spelling the pa name not written exactly "pa" (PA=, Pa=)
 *   odd_value  a value holding a control character, or a decoded "pa=" (a link inside a field)
 *
 * @param list<array{key: string, rawKey: string, raw: string, value: string}> $parts
 */
function upiBankQrFlaw(array $parts): string
{
    $seen = [];
    foreach ($parts as $p) {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/', $p['rawKey']) !== 1) {
            return 'odd_key';
        }
        if (isset($seen[$p['key']])) {
            return 'dup_key';
        }
        $seen[$p['key']] = true;
        if ($p['key'] === 'pa' && $p['rawKey'] !== 'pa') {
            return 'pa_spelling';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $p['value']) === 1
            || preg_match('/(^|[^a-z0-9])pa\s*=/i', (string) preg_replace('/\s+/', '', $p['value'])) === 1) {
            return 'odd_value';
        }
    }
    return '';
}

/**
 * pg3-00: today's link rebuilt on the bank's own QR. The template is the text an ICICI eazypay
 * QR reads as (upi://pay?pa=...&pn=...&mc=...&tr=...). Its merchant fields are copied exactly as
 * written, in their order; am / cu / tn are ours (the fare, INR, the PNR).
 *
 * null (= use the ordinary link) when the template is not a upi://pay link, has no pa, pays a
 * different VPA from $vpa (the one pa, decoded, must BE the VPA - no spaces trimmed away), has
 * any flaw upiBankQrFlaw() names (a repeated or encoded parameter name, ...), or is SIGNED
 * (sign=...): adding an amount to a signed QR breaks its signature, so a signed QR is never
 * rewritten.
 */
function upiLinkBankQr(string $template, string $vpa, float $amount, string $note = ''): ?string
{
    if (strlen($template) > 1000) {
        return null;
    }
    $parts = upiQueryParts($template);
    if ($parts === null || $parts === [] || upiBankQrFlaw($parts) !== '') {
        return null;
    }
    $pa = '';
    foreach ($parts as $p) {
        if ($p['key'] === 'sign') {
            return null;
        }
        if ($p['key'] === 'pa') {
            $pa = $p['value'];
        }
    }
    if ($pa === '' || trim($vpa) === '' || strcasecmp($pa, trim($vpa)) !== 0) {
        return null;
    }
    $keep = [];
    foreach ($parts as $p) {
        if (in_array($p['key'], ['am', 'cu', 'tn'], true)) {
            continue;
        }
        $keep[] = $p['rawKey'] . '=' . $p['raw'];
    }
    $keep[] = 'am=' . number_format($amount, 2, '.', '');
    $keep[] = 'cu=INR';
    if ($note !== '') {
        $keep[] = 'tn=' . rawurlencode($note);
    }
    return 'upi://pay?' . implode('&', $keep);
}

/**
 * Build a "match this text against any of these places" SQL fragment,
 * giving every arm its own bound placeholder.
 *
 * Prepared statements are NOT emulated on this connection (see
 * includes/db.php), so MySQL binds placeholders positionally: a named
 * placeholder written twice needs two bound values, and passing one raises
 * SQLSTATE[HY093] "Invalid parameter number" rather than reusing the value.
 * A search across three columns written as `a LIKE :q OR b LIKE :q` is
 * therefore not a slow query — it is a 500 on every non-empty search.
 *
 * Each $arm is an SQL expression containing '%s' where the placeholder
 * belongs, which keeps the EXISTS-subquery form expressible:
 *
 *     $sql = sqlSearchClause([
 *         'b.pnr LIKE %s',
 *         'EXISTS (SELECT 1 FROM booking_passengers p
 *                   WHERE p.booking_id = b.id AND p.full_name LIKE %s)',
 *     ], $q, $params);
 *
 * Arms are trusted SQL and must never be built from user input; only $text
 * is user-supplied, and it is bound, never interpolated.
 *
 * @param  array<int, string>   $arms   SQL expressions, each containing one '%s'
 * @param  array<string, mixed> $params bound-parameter bag, appended to in place
 * @return string  parenthesised OR-clause, or '' when there is nothing to match
 */
function sqlSearchClause(array $arms, string $text, array &$params, string $prefix = 'q'): string
{
    $text = trim($text);

    if ($text === '' || $arms === []) {
        return '';
    }

    $parts = [];
    foreach (array_values($arms) as $i => $arm) {
        $key            = $prefix . $i;
        $parts[]        = str_replace('%s', ':' . $key, $arm);
        $params[$key]   = '%' . $text . '%';
    }

    return '(' . implode(' OR ', $parts) . ')';
}


/* WhatsApp delivery state of the ticket message for ONE booking (ticket
   page, 17 Sep 2026): the passenger reads "sent to WhatsApp ••••1507" or an
   honest "could not deliver — send it yourself" instead of guessing whether
   the office's message went. Reads the newest whatsapp row Notify wrote to
   message_logs; the number is masked to its last four digits. Never throws:
   the ticket must render even when the log table is unavailable.

   8 Oct 2026 (D6-01 + D6-M3) — never fake delivery:
     · the REAL outcome lives in msg_ledger (the AiSensy status poll and the
       ticket queue write delivered / read / failed there), so it is read
       first; message_logs is only the fallback;
     · only the passenger's ticket sends count (purpose ticket /
       aisensy_ticket / ticket_resend) — a seller's copy logged against the
       same booking used to answer "sent ✅ ••••<agent's number>" exactly when
       the passenger's own send had failed;
     · with $custPhone the recipient must be the booking's contact or alt
       number (last 10 digits);
     · 'state' = delivered (delivered/read) | failed (failed/skipped) |
       pending (accepted/sent/queued — AiSensy "sent" is only the single
       tick). 'ok' stays for older clients and now means delivered. */
function shg_wa_last(int $bookingId, string $custPhone = ''): ?array
{
    if ($bookingId <= 0) {
        return null;
    }
    $last10 = static fn(string $p): string => substr(preg_replace('/\D/', '', $p) ?? '', -10);
    $want = [];
    if ($custPhone !== '') {
        $want[] = $last10($custPhone);
        try {
            $alt = (string) Database::scalar('SELECT alt_phone FROM bookings WHERE id = :b', ['b' => $bookingId], '');
            if ($alt !== '') { $want[] = $last10($alt); }
        } catch (Throwable $e) {
            // no alt_phone column on an old schema: the contact number alone
        }
        $want = array_values(array_filter(array_unique($want), static fn(string $d): bool => strlen($d) === 10));
    }
    $pick = static function (array $rows) use ($want, $last10): ?array {
        foreach ($rows as $r) {
            if ($want === [] || in_array($last10((string) ($r['to_number'] ?? '')), $want, true)) {
                return $r;
            }
        }
        return null;
    };
    $purposes = "('ticket','aisensy_ticket','ticket_resend')";

    $row = null;
    try {
        $row = $pick(Database::fetchAll(
            "SELECT status, to_number, error, created_at FROM msg_ledger
              WHERE booking_id = :b AND channel = 'whatsapp' AND COALESCE(purpose, '') IN $purposes
              ORDER BY id DESC LIMIT 25",
            ['b' => $bookingId]
        ));
    } catch (Throwable $e) {
        $row = null;   // ledger not migrated on this server
    }
    if ($row === null) {
        try {
            $row = $pick(Database::fetchAll(
                "SELECT status, to_number, error, created_at FROM message_logs
                  WHERE booking_id = :b AND channel = 'whatsapp' AND COALESCE(purpose, '') IN $purposes
                  ORDER BY id DESC LIMIT 25",
                ['b' => $bookingId]
            ));
        } catch (Throwable $e) {
            try {   // message_logs without a purpose column: the old read, still recipient-filtered
                $row = $pick(Database::fetchAll(
                    "SELECT status, to_number, error, created_at FROM message_logs WHERE booking_id = :b AND channel = 'whatsapp' ORDER BY id DESC LIMIT 25",
                    ['b' => $bookingId]
                ));
            } catch (Throwable $e2) {
                return null;
            }
        }
    }
    if ($row === null) {
        return null;
    }
    $digits = preg_replace('/\D/', '', (string) ($row['to_number'] ?? '')) ?? '';
    $status = strtolower((string) ($row['status'] ?? ''));
    $state  = in_array($status, ['delivered', 'read'], true) ? 'delivered'
            : (in_array($status, ['failed', 'skipped'], true) ? 'failed' : 'pending');
    $code   = preg_match('/\(code (\d{4,6})\)/', (string) ($row['error'] ?? ''), $m) ? $m[1] : '';
    return [
        'status' => $status,
        'state'  => $state,
        'ok'     => $state === 'delivered',
        'last4'  => $digits !== '' ? substr($digits, -4) : '',
        'code'   => $code,
        'at'     => (string) ($row['created_at'] ?? ''),
    ];
}

/**
 * Customer-facing view of one booking (4 Sep 2026). This is the shape
 * /api/track.php has always answered with, lifted into a shared helper so
 * /api/my-bookings.php returns the very same thing and the app's
 * bookingFromServer() adapter reads both identically.
 *
 * @param array<string, mixed> $detail BookingService::detail() row
 * @return array<string, mixed>
 */
/**
 * 26 Nov 2026 (fx2): did the customer send any payment proof for this booking - a UTR / reference
 * on a payment row, or a payment screenshot? On a database error the answer is true, so the app
 * keeps its old, safe "being checked" wording rather than asking someone who paid to pay again.
 */
function shg_payment_proof_sent(int $bookingId): bool
{
    if ($bookingId <= 0) {
        return true;
    }
    try {
        if (Database::exists("SELECT 1 FROM payments WHERE booking_id = :b AND utr_number IS NOT NULL AND TRIM(utr_number) <> ''", ['b' => $bookingId])) {
            return true;
        }
        return Database::exists('SELECT 1 FROM payment_screenshots WHERE booking_id = :b', ['b' => $bookingId]);
    } catch (Throwable $e) {
        return true;
    }
}

/** pro1 (24 Dec 2026): a ticket stays "upcoming" this many days after its travel date while the coach is not marked arrived
 *  (route r2 leaves at 13:00 and reaches the far end after midnight two days later). assets/js/08-signin.js tripOpen() = the same. */
const SHG_TRIP_OPEN_DAYS = 2;

/** The same rule as SQL, on booking_legs `bl`. */
function shg_trip_open_sql(): string
{
    return '(bl.travel_date >= CURDATE() OR (bl.travel_date >= CURDATE() - INTERVAL ' . SHG_TRIP_OPEN_DAYS . " DAY
                 AND NOT EXISTS (SELECT 1 FROM schedules sx WHERE sx.id = bl.schedule_id AND sx.status = 'arrived')))";
}

/**
 * pro1 (24 Dec 2026): may the passenger rate this trip? Yes once a coach is marked arrived - or 54 hours after the
 * departure: the "arrived" button is often not pressed, and then nobody on that bus was ever asked for a rating.
 * A departure the office cancelled is never rated.
 *
 * @param array<int, array<string, mixed>> $legs rows with travel_date, dep_time, schedule_status, leg_type
 */
function shg_trip_ratable(array $legs): bool
{
    foreach ($legs as $leg) {
        $st = (string) ($leg['schedule_status'] ?? '');
        if ($st === 'arrived') {
            return true;
        }
        if ($st === 'cancelled' || (string) ($leg['leg_type'] ?? 'outbound') !== 'outbound') {
            continue;
        }
        $dep = strtotime((string) ($leg['travel_date'] ?? '') . ' ' . substr((string) ($leg['dep_time'] ?? '00:00:00'), 0, 8));
        if ($dep !== false && (string) ($leg['travel_date'] ?? '') !== '' && $dep + 54 * 3600 <= time()) {
            return true;
        }
    }
    return false;
}

/**
 * pro1 (24 Dec 2026): what a passenger sees of the refund after a cancellation - the refund desk's own state
 * (includes/refunddesk.php; the owner settles by hand, nothing here changes money). null = not a cancelled booking.
 *
 * @param array<string, mixed> $detail
 * @return array{state: string, amount: float, ref: string}|null state: checking | approved | sent | denied | none
 */
function shg_customer_refund_state(array $detail): ?array
{
    if (!in_array((string) ($detail['status'] ?? ''), ['cancelled', 'rejected'], true)) {
        return null;
    }
    $ref = preg_replace('/[^A-Za-z0-9]/', '', (string) ($detail['refund_ref'] ?? '')) ?? '';
    $st  = (string) ($detail['refund_status'] ?? 'none');
    $state = match ($st) {
        'pending'   => 'checking',
        'processed' => $ref !== '' ? 'sent' : 'approved',
        'denied'    => 'denied',
        default     => 'none',
    };
    if ($state === 'none' && (string) $detail['status'] === 'rejected') {
        return null;   // a refused payment has its own "send it again" note
    }
    return [
        'state'  => $state,
        'amount' => in_array($state, ['none', 'denied'], true) ? 0.0 : round((float) ($detail['refund_amount'] ?? 0), 2),
        'ref'    => $state === 'sent' ? substr($ref, -4) : '',
    ];
}

/** pro1: the ticket's own short page (ticket/view.php) - opens on any phone and holds the "change date" request. '' = none. */
function shg_ticket_page(array $detail): string
{
    if (($detail['status'] ?? '') !== 'confirmed') {
        return '';
    }
    try {
        require_once INCLUDE_PATH . '/ticketlink.php';
        return TicketLink::forBooking((int) ($detail['id'] ?? 0));
    } catch (Throwable $e) {
        return '';
    }
}

function shg_customer_payload(array $detail): array
{
    $legs = array_map(static function (array $leg): array {
        return [
            'type'        => $leg['leg_type'],
            // The booking app keys its route catalogue by route_code ('r1'),
            // so hand it back — without it a ticket pulled from the server
            // cannot be matched to a bus for the status screen.
            'routeCode'   => $leg['route_code'],
            'seats'       => $leg['seats'] ?? [],
            'from'        => $leg['from_city'],
            'to'          => $leg['to_city'],
            'date'        => $leg['travel_date'],
            'busName'     => $leg['bus_name'],
            'depTime'     => substr((string) $leg['dep_time'], 0, 5),
            // duration_text '' = arrival deliberately blanked — no false clock.
            'arrTime'     => (string) ($leg['duration_text'] ?? '') === '' ? '' : substr((string) $leg['arr_time'], 0, 5),
            'boarding'    => $leg['boarding_stop'],
            'drop'        => $leg['drop_stop'],
            'crewName'    => $leg['crew_name'],
            'crewPhone'   => $leg['crew_phone'],
            // The office's delay / cancellation (Admin -> Trips), so the app
            // ticket can say so (8 Oct 2026, D7-M2). Display only.
            'delayMin'    => max(0, (int) ($leg['delay_minutes'] ?? 0)),
            'delayNote'   => (string) ($leg['delay_note'] ?? ''),
            'tripStatus'  => (string) ($leg['schedule_status'] ?? ''),
        ];
    }, $detail['legs'] ?? []);

    /* The first leg = the outbound one (detail() lists a round trip's return
       leg first); its delay and trip status also ride at the top level. */
    $firstLeg = null;
    foreach ($detail['legs'] ?? [] as $lg) {
        if ((string) ($lg['leg_type'] ?? 'outbound') === 'outbound') { $firstLeg = $lg; break; }
    }
    $firstLeg ??= ($detail['legs'][0] ?? []);
    $isConfirmed = ($detail['status'] ?? '') === 'confirmed';

    /* Has the journey actually finished? Drives the "rate your trip" card:
       a rating collected before arrival is not a rating of the journey.
       Read off the legs, which already carry the schedule row, so this
       costs no extra query even on a 30-booking My Bookings page. */
    $arrived = false;
    foreach ($detail['legs'] ?? [] as $lg) {
        if ((string) ($lg['schedule_status'] ?? '') === 'arrived') { $arrived = true; break; }
    }

    $createdAt = !empty($detail['created_at']) ? strtotime((string) $detail['created_at']) : false;

    return [
        'pnr'         => $detail['pnr'],
        'ticketNumber'=> $detail['ticket_number'] ?? '',
        'status'      => $detail['status'],
        // Computed server-side so the ticket, track.php, my-bookings.php and
        // the My Bookings list all show the same "Upcoming" / "Departed" pill.
        'live_status' => Ticket::liveStatus($detail),
        'total'       => (float) $detail['total_amount'],
        'farePerSeat' => (float) ($detail['fare_per_seat'] ?? 0),
        'currency'    => $detail['currency'],
        'paidAmount' => (float) Database::scalar("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = :b AND status = 'verified'", ['b' => (int) $detail['id']], 0),
        'isCod'       => (bool) $detail['is_cod'],
        'seats'       => $detail['seats'],
        'passengers'  => array_map(static fn(array $p): array => [
            'name'    => $p['full_name'],
            'seat'    => $p['seat_no'],
            'age'     => $p['age'],
            'gender'  => $p['gender'],
            'special' => $p['special_need'] ?? null,
        ], $detail['passengers'] ?? []),
        'legs'        => $legs,
        'arrived'     => $arrived,
        'canRate'     => shg_trip_ratable($detail['legs'] ?? []),   // pro1
        'refund'      => shg_customer_refund_state($detail),        // pro1
        'ticketPage'  => shg_ticket_page($detail),                  // pro1
        'advance'     => (float) ($detail['advance_amount'] ?? 0),  // pro1: this part is never refunded
        'payment'     => [
            'method' => $detail['payment']['method'] ?? '',
            'status' => $detail['payment']['status'] ?? '',
            'utr'    => $detail['payment']['utr_number'] ?? '',
            // Why a payment was refused, so the ticket page can show the real
            // reason instead of a generic "could not be verified".
            'reason' => (string) ($detail['payment']['reject_reason'] ?? ($detail['cancel_reason'] ?? '')),
            /* 26 Nov 2026 (fx2): has the customer SENT a payment proof (a UTR, or a screenshot) for an
               unpaid online booking? false = not yet, so the app says "pay now" instead of "being
               checked". null = not asked (confirmed, COD, cancelled) - the app then guesses nothing.
               Two indexed lookups, only for a pending online booking. */
            'proof'  => (($detail['status'] ?? '') === 'pending' && empty($detail['is_cod']))
                ? shg_payment_proof_sent((int) $detail['id'])
                : null,
        ],
        'canCancel'   => in_array($detail['status'], ['pending', 'confirmed'], true),
        'ticketUrl'   => $detail['status'] === 'confirmed'
            ? Ticket::downloadUrl((string) $detail['pnr'])
            : null,
        // "Where is my bus?" — public keyed page, shareable with the family.
        'trackUrl'    => $detail['status'] === 'confirmed'
            ? Ticket::trackUrl((string) $detail['pnr'])
            : null,
        'createdAt'   => $createdAt !== false ? $createdAt * 1000 : null,
        /* 8 Oct 2026 additions — every key above is unchanged. */
        // The country of the contact number (bookings.contact_country_code,
        // '91' / '977' / ''), so a Nepal number is not printed as +91 (D6-14).
        'contactCountry' => (string) ($detail['contact_country_code'] ?? ''),
        // The keyed verify page, for the on-screen QR (D6-18): the same URL
        // the PNG and PDF QR carry, so a phone camera opens the live status.
        'verifyUrl'   => $isConfirmed
            ? appUrl('verify-ticket.php') . '?pnr=' . urlencode((string) $detail['pnr']) . '&k=' . Ticket::downloadToken((string) $detail['pnr'])
            : null,
        // Office delay / trip status of the first leg (D7-M2): display only,
        // never a booking-status or refund change (the owner settles by hand).
        'delayMin'    => max(0, (int) ($firstLeg['delay_minutes'] ?? 0)),
        'delayNote'   => (string) ($firstLeg['delay_note'] ?? ''),
        'tripStatus'  => (string) ($firstLeg['schedule_status'] ?? ''),
        /* 30 Nov 2026 (bank1): what the customer still owes and where to pay it - see shg_customer_pay_state(). */
        'pay'         => shg_customer_pay_state($detail),
    ] + shg_customer_bus_line($detail, $firstLeg);
}

/**
 * app1 (1 Dec 2026, A4): "तपाईंको बस · Your bus" for the app ticket - the outbound leg's coach
 * when the office shows it on the website with a bus phone (SiteFacts::publicBusForSchedule).
 * [] while switch ticket_bus_line_on is OFF (the payload stays exactly as before), else
 * ['busLine' => {code,name,number,phone,tel,wa} | null] (null = no bus assigned / not public).
 *
 * @param array<string,mixed> $detail
 * @param array<string,mixed> $firstLeg
 * @return array<string,mixed>
 */
function shg_customer_bus_line(array $detail, array $firstLeg): array
{
    try {
        if (!class_exists('SiteFacts')) {
            require_once INCLUDE_PATH . '/sitefacts.php';
        }
        if (!SiteFacts::ticketBusLineOn()) {
            return [];
        }
        $bus = SiteFacts::publicBusForSchedule((int) ($firstLeg['schedule_id'] ?? 0));
        return ['busLine' => $bus !== null ? $bus + ['label' => SiteFacts::busLineLabel($bus)] : null];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * bank1 (30 Nov 2026): the customer's pay box for My Tickets / the home screen - DISPLAY ONLY,
 * nothing here marks money paid (the office verifies every payment).
 *
 *   null                when nothing is owed and nothing to say (cancelled, expired, ...)
 *   state 'paid'        a confirmed ticket with nothing due          भुक्तानी भयो · Paid
 *   state 'due'         money is due, no proof yet                   बाँकी · Due  + the Pay button
 *   state 'checking'    a UTR / screenshot was sent                  जाँच हुँदैछ · Being checked
 *   state 'rejected'    the office could not verify it               + "send again"
 *
 * The button: a pending online booking -> smartpay.php with the ticket key (amount, UPI QR or -
 * for a NEPAL sale, PayQr::isNepalSale - the Nepal QR, the UTR / screenshot box, live status);
 * a confirmed pay-at-boarding ticket with money due -> pay.php with the key (free ways + UTR box);
 * a rejected one -> the app ticket (#/ticket/<PNR>) where the proof is sent again.
 * dueLabel = रू for a Nepal sale (the NPR frozen on the sale), ₹ otherwise. bankSeen = a bank
 * credit (PayCredits) already SUGGESTS this booking: "the bank shows it, the office is confirming".
 * bank = the company bank account (CompanyBank) of the sale's country, only when one is set up.
 *
 * @param array<string,mixed> $detail BookingService::detail() row
 * @return array<string,mixed>|null
 */
function shg_customer_pay_state(array $detail): ?array
{
    try {
        $id     = (int) ($detail['id'] ?? 0);
        $pnr    = (string) ($detail['pnr'] ?? '');
        $status = (string) ($detail['status'] ?? '');
        $isCod  = !empty($detail['is_cod']);
        if ($id <= 0 || $pnr === '' || !in_array($status, ['pending', 'rejected', 'confirmed'], true)) {
            return null;
        }
        $total = (float) ($detail['total_amount'] ?? 0);
        $paid  = (float) Database::scalar("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = :b AND status = 'verified'", ['b' => $id], 0);
        $due   = round(max(0.0, $total - $paid), 2);
        if ((float) ($detail['advance_amount'] ?? 0) > 0) {   // adv1: a pending advance booking asks only for its advance
            require_once INCLUDE_PATH . '/advancepay.php';
            $due = AdvancePay::dueNow($detail, $paid);
        }
        if ($status === 'confirmed' && $due <= 0.009) {
            return ['state' => 'paid', 'label' => 'भुक्तानी भयो · Paid', 'due' => 0.0, 'dueLabel' => '', 'url' => '', 'btn' => '', 'bankSeen' => false, 'bank' => [], 'nepal' => false, 'remarks' => ''];
        }
        if ($due <= 0.009 || ($status === 'confirmed' && !$isCod)) {
            return null;
        }
        foreach (['payqr.php', 'companybank.php', 'paycredits.php'] as $f) {
            if (is_file(INCLUDE_PATH . '/' . $f)) {
                require_once INCLUDE_PATH . '/' . $f;
            }
        }
        $nepal = class_exists('PayQr') && PayQr::isNepalSale($detail);
        $dueLabel = $nepal ? 'रू ' . number_format(PayQr::nprDue($detail, $due)) : inr($due);
        $key   = class_exists('Ticket') ? Ticket::downloadToken($pnr) : '';
        $pay   = $detail['payment'] ?? [];
        /* pay1: with the one payment page (pay_one_page_on) every button opens pay.php, and a
           pay-at-boarding ticket whose online UTR waits on its money row (CodPayClaim) says
           "being checked" (display only - the row stays cod_pending until the office settles it). */
        $onePay = Settings::getBool('pay_one_page_on', false);
        if ($status === 'rejected') {
            $state = 'rejected';
        } elseif ($isCod) {
            $state = trim((string) ($pay['utr_number'] ?? '')) !== '' && (string) ($pay['status'] ?? '') === 'pending' ? 'checking' : 'due';
            if ($onePay && $state === 'due') {
                if (!class_exists('CodPayClaim') && is_file(INCLUDE_PATH . '/payadapter.php')) {
                    require_once INCLUDE_PATH . '/payadapter.php';
                }
                if (class_exists('CodPayClaim') && CodPayClaim::current($id) !== null) {
                    $state = 'checking';
                }
            }
        } else {
            $state = shg_payment_proof_sent($id) ? 'checking' : 'due';
        }
        $url = match (true) {
            $onePay                => shg_pay_url($pnr, true, true),   // = the COD link's own shape
            $status === 'rejected' => '#/ticket/' . rawurlencode($pnr),
            $isCod                 => '/pay.php?pnr=' . rawurlencode($pnr) . ($key !== '' ? '&k=' . rawurlencode($key) : ''),
            default                => '/smartpay.php?pnr=' . rawurlencode($pnr) . ($key !== '' ? '&k=' . rawurlencode($key) : ''),
        };
        $bankSeen = false;
        if (class_exists('PayCredits') && PayCredits::ready()) {
            $bankSeen = Database::exists("SELECT 1 FROM bank_credits WHERE booking_id = :b AND state = 'matched' AND acted_at IS NULL", ['b' => $id]);
        }
        $labels = [
            'due'      => 'बाँकी · Due',
            'checking' => 'जाँच हुँदैछ · Being checked',
            'rejected' => 'मिलेन — फेरि पठाउनुहोस् · Not verified, send again',
        ];
        return [
            'state'    => $state,
            'label'    => $labels[$state],
            'due'      => $due,
            'dueLabel' => $dueLabel,
            'url'      => $url,
            'btn'      => $state === 'rejected' ? '🔁 फेरि पठाउनुहोस् · Send proof again' : '💳 बैंक / QR बाट तिर्नुहोस् · Pay',
            'bankSeen' => $bankSeen,
            'bank'     => class_exists('CompanyBank') && $state !== 'checking' ? CompanyBank::rows($nepal ? 'NP' : 'IN') : [],
            'nepal'    => $nepal,
            'remarks'  => $nepal ? 'Remarks मा ' . $pnr . ' लेख्नुहोस् · Write ' . $pnr . ' in remarks' : 'Remarks / Note: ' . $pnr,
        ];
    } catch (Throwable $e) {
        Logger::warning('customer pay state failed', ['err' => $e->getMessage()]);
        return null;
    }
}

/**
 * FALLBACK ONLY since 24 Sep 2026 — HarfBuzz (includes/devshape.php) now
 * shapes Devanagari for GD and the PDFs; this runs only when that is
 * unavailable. The 10 Sep claim below that GD forms conjuncts was wrong:
 * measured on the live VPS, libgd 2.3.3 links FreeType only, and यात्रु,
 * जम्मा, कृष्ण printed with a visible halant (यात्‌रु).
 *
 * The one piece of Devanagari shaping neither of our text engines does.
 *
 * (10 Sep 2026 note, kept for history:) GD/FreeType
 * forms the Devanagari conjuncts and the reph correctly (यात्रु, कृष्ण,
 * निर्मला), and Pdf::textCID maps codepoints straight to glyphs. NEITHER
 * performs the Indic shaper's REORDERING step. The short-i matra ि is
 * stored AFTER its consonant and must be DRAWN BEFORE it, so "सिता" came
 * out with the hook on the wrong side, and every Nepali name carrying an
 * i was quietly wrong on the ticket, the chalani and the PDF.
 *
 * ि is the only pre-base sign in Devanagari, so moving it one position is
 * the whole fix. Call it at the DRAWING boundary and nowhere else — the
 * transform is deliberately NOT idempotent, and running it twice would
 * carry the matra past a second consonant.
 *
 * A matra that follows a CONJUNCT (स्थि, क्षि, ओर्लि) is left where it is:
 * moving it in front of the cluster stops the font forming the conjunct at
 * all, and a correct conjunct with a misplaced hook reads better than a
 * broken one. Those are rare in names, while every single-consonant case —
 * सिता, दिपक, हरि, बिमला, अधिकारी, टिकट, मिनेट — now comes out right.
 */
function dev_shape(string $text): string
{
    if (!str_contains($text, "\u{093F}")) {
        return $text;
    }
    $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out   = [];
    foreach ($chars as $ch) {
        if ($ch !== "\u{093F}") { $out[] = $ch; continue; }
        $i = count($out) - 1;
        if ($i >= 0 && $out[$i] === "\u{093C}") { $i--; }            // step over a nukta
        $cp = $i >= 0 ? mb_ord($out[$i], 'UTF-8') : 0;
        $isConsonant = ($cp >= 0x0915 && $cp <= 0x0939)
            || ($cp >= 0x0958 && $cp <= 0x095F) || ($cp >= 0x0978 && $cp <= 0x097F);
        // nothing to attach to, or the consonant is the tail of a conjunct
        if (!$isConsonant || ($i >= 1 && $out[$i - 1] === "\u{094D}")) { $out[] = $ch; continue; }
        array_splice($out, $i, 0, ["\u{093F}"]);
    }
    return implode('', $out);
}
