<?php
/**
 * gst1 (17 Dec 2026): the GSTIN stands beside the CIN wherever a ticket is shown, an invoice for a booking made
 * before the registration carries no GSTIN, and "TAX INVOICE" is said only when tax was charged.
 */
declare(strict_types=1);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('SHG_APP', true);
require_once __DIR__ . '/../includes/bootstrap.php';
foreach (['ticket', 'pdf', 'counterdesk', 'sitefacts'] as $f) {
    if (is_file(INCLUDE_PATH . "/$f.php")) { require_once INCLUDE_PATH . "/$f.php"; }
}
$pass = 0; $fail = 0;
$ok = static function (bool $c, string $n) use (&$pass, &$fail): void { $c ? $pass++ : $fail++; echo($c ? '  ok   ' : '  FAIL ') . $n . "\n"; };
$root = dirname(__DIR__);
$G = '24ABCDE1234F1Z5';   // a made-up number
$was = Settings::getString('company_gstin', '');

/** every text the invoice draws */
$texts = static function (array $over) : string {
    $b = $over + ['pnr' => 'SHG-T-1', 'contact_phone' => '+919000000001', 'from_city' => 'Surat', 'to_city' => 'Rupaidiha', 'base_total' => 1800, 'group_discount' => 0,
        'coupon_discount' => 0, 'tier_discount' => 0, 'points_value' => 0, 'tax_amount' => 0, 'booking_fee' => 0, 'total_amount' => 1800, 'created_at' => '2026-12-16 10:00:00', 'entity' => 'IN', 'counter_code' => ''];
    $m = new ReflectionMethod(Ticket::class, 'renderInvoicePdf');
    $m->setAccessible(true);
    $raw = $m->invoke(null, $b)->output();
    $out = $raw;
    if (preg_match_all('~stream\r?\n(.*?)\nendstream~s', $raw, $s)) {
        foreach ($s[1] as $z) { $u = @gzuncompress($z); $out .= $u === false ? '' : $u; }
    }
    return $out;
};
try {
    Settings::set('company_gstin', $G, 'string', 'company', true);
    Settings::flush();
    $new = $texts([]);
    $ok(str_contains($new, 'GSTIN: ' . $G), 'invoice from 15 Dec 2026 carries the GSTIN');
    $ok(!str_contains($new, 'TAX INVOICE'), 'no tax charged: not called a TAX INVOICE');
    $ok(!str_contains($new, 'not currently GST-registered'), 'and not called unregistered');
    $ok(str_contains($texts(['tax_amount' => 90.0, 'total_amount' => 1890]), 'TAX INVOICE'), 'tax charged: TAX INVOICE');
    $old = $texts(['created_at' => '2026-12-14 23:59:00', 'tax_amount' => 90.0]);
    $ok(!str_contains($old, $G) && !str_contains($old, 'TAX INVOICE') && str_contains($old, 'not currently GST-registered'), 'a booking before the registration: no GSTIN, plain invoice');
    $ok(Settings::companyFor(null, 'IN')['gstin'] === $G, 'the India company carries it');
    $np = Settings::companyFor(null, 'NP');
    $ok($np['entity'] !== 'NP' || $np['gstin'] === '', 'the Nepal company never prints an Indian GSTIN');
    $ok((SiteFacts::boot()['brand']['gstin'] ?? '') === $G, 'the website gets it');
} finally {
    Settings::set('company_gstin', $was, 'string', 'company', true);
    Settings::flush();
}
$src = static fn (string $f): string => (string) file_get_contents("$root/$f");
$ok(substr_count($src('assets/js/11-pdf-ticket.js'), 'companyRegLine()') === 7 && !str_contains($src('assets/js/11-pdf-ticket.js'), 'CONFIG.company.cin'), 'phone-made picture + PDF: CIN and GSTIN from one line');
$ok(str_contains($src('assets/js/11-pdf-ticket.js'), 'function companyRegLine()'), 'the one line exists');
$ok(str_contains(($src('admin/ticket-80mm.php') . $src('includes/slip80.php')), 'GSTIN <?='), 'counter 80 mm slip');
$ok(str_contains($src('assets/js/07-checkout.js'), 'GSTIN: '), 'ticket page');
$ok(str_contains($src('includes/ticketclean.php'), 'GSTIN ') && str_contains($src('ticket/view.php'), 'GSTIN ') && str_contains($src('verify-ticket.php'), 'GSTIN '), 'WhatsApp picture, shared ticket page, verify page');
echo "\n  gst1-ticket: $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
