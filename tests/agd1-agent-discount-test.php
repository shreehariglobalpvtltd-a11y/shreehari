<?php
/**
 * agd1-agent-discount-test.php — 4 Dec 2026: an AGENT's desk discount on the app counter checkout
 * (api/book.php) and the seat map's "Book seat" (admin/seatmap.php) is taken from the agent's own
 * commission, Cash only - the same rule as SmartBook / QuickTicket::sell (staff-discount-test runs
 * that rule for real through BookingService). Static checks that both doors now use it.
 *   php tests/agd1-agent-discount-test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0; $fail = 0;
$ok = static function (bool $c, string $m) use (&$pass, &$fail): void { if ($c) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m\n"; } };
$book = (string) file_get_contents($root . '/api/book.php');
$seat = (string) file_get_contents($root . '/admin/seatmap.php');
foreach (['api/book.php' => $book, 'admin/seatmap.php' => $seat] as $f => $s) {
    $ok(str_contains($s, "AgentWallet::isAgentRow("), "$f: an agent seller is recognised");
    $ok(str_contains($s, "\$seller['discountFromCommission'] = "), "$f: the discount is capped at the agent's commission (BookingService)");
    $ok(str_contains($s, 'AgentWallet::chargeDeskDiscount($agentDiscId') && str_contains($s, 'BookingService::deskCharge() > 0'), "$f: the discount is taken off the agent's commission after the sale");
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($root . '/' . $f) . ' 2>&1', $o, $rc);
    $ok($rc === 0, "$f lints");
}
$ok(str_contains($book, "if (\$counterPay !== 'cash')") && str_contains($book, 'A discount works on Cash sales only'), 'api/book.php: an agent discount needs a Cash sale');
$ok((bool) preg_match("/'paymentMethod' => 'cash',\s*\/\/ Counter discount/", $seat), 'admin/seatmap.php: the seat-map sale is always Cash');
echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
