<?php
/**
 * ic1 (31 Dec 2026): the door to the bank for a page that lives on another address (admin/pay-lab.php is on
 * .network; ICICI's page opens only from https://www.shreehariglobal.in). Goes on only to a bank address this
 * server signed itself (icici_door_url) - never an open redirect. Starts nothing and writes nothing.
 */
declare(strict_types=1);

require_once __DIR__ . '/icici_booking.php';

$url = (string) base64_decode(strtr(Security::clean((string) ($_GET['u'] ?? ''), 2000), '-_', '+/'), true);
if (!icici_is_bank_url($url) || !hash_equals(icici_door_sign($url), (string) (is_string($_GET['s'] ?? null) ? $_GET['s'] : ''))) {
    http_response_code(404);
    icici_render_page('पेज भेटिएन', '<p>This payment link is not valid. Please start again.</p>', 'bad');
    exit;
}
icici_bank_hop($url);
