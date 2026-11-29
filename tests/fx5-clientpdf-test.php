<?php
/**
 * fx5-clientpdf-test.php — the browser's fallback ticket (assets/js/11-pdf-ticket.js)
 * says what the server ticket says (fx5, 29 Nov 2026).
 *
 *   1. runs tests/fx5-clientpdf-test.js (node): the real canvas / jsPDF drawings,
 *      one flag by direction, BS date, Nepali + English pay-at-boarding band;
 *   2. parity: the JS helpers' flag (fbFlagCc) and BS date (fbBsDate) for a fixed
 *      list of cases equal the server's Ticket::flagByDirection() and Ticket::bsDate().
 *
 * Reads only (Settings cache, no rows written, no files kept).
 *
 *   php -c .claude/php-dev.ini tests/fx5-clientpdf-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/ticket.php';
if (!class_exists('Boarding')) { require_once INCLUDE_PATH . '/boarding.php'; }

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$js = __DIR__ . DIRECTORY_SEPARATOR . 'fx5-clientpdf-test.js';
$node = trim((string) (getenv('NODE_BIN') ?: 'node'));

echo "\n== fx5 client fallback ticket: node drawings ==\n";
$out = []; $rc = 1;
exec(escapeshellarg($node) . ' ' . escapeshellarg($js) . ' 2>&1', $out, $rc);
$tail = '';
foreach ($out as $line) { if (preg_match('/\d+ passed, \d+ failed/', $line)) { $tail = trim($line); } }
foreach ($out as $line) { if (str_contains($line, 'FAIL')) { echo '    ' . $line . "\n"; } }
check('node tests/fx5-clientpdf-test.js passes', $rc === 0, $tail !== '' ? $tail : 'exit ' . $rc);

echo "\n== parity with the server ticket ==\n";
$jout = []; $jrc = 1;
exec(escapeshellarg($node) . ' ' . escapeshellarg($js) . ' --json', $jout, $jrc);
$data = json_decode(implode("\n", $jout), true);
check('helper outputs read from node', $jrc === 0 && is_array($data) && !empty($data['flags']) && !empty($data['bs']));
if (is_array($data)) {
    foreach ((array) ($data['flags'] ?? []) as $c) {
        $srv = Ticket::flagByDirection(['from_city' => (string) $c['from'], 'to_city' => (string) $c['to']]);
        check('flag ' . ($c['from'] === '' ? '(empty)' : $c['from']) . ' -> ' . $c['to'] . ': JS = server', $srv === $c['cc'], 'js ' . $c['cc'] . ' / server ' . $srv);
    }
    $bs = new ReflectionMethod(Ticket::class, 'bsDate');
    $bs->setAccessible(true);
    foreach ((array) ($data['bs'] ?? []) as $c) {
        $srv = (string) $bs->invoke(null, (string) $c['date']);
        check('BS ' . ($c['date'] === '' ? '(empty)' : $c['date']) . ': JS = server', $srv === (string) $c['ne'], 'js "' . $c['ne'] . '" / server "' . $srv . '"');
        check('BS ' . ($c['date'] === '' ? '(empty)' : $c['date']) . ': romanised only when the Devanagari exists', ($c['ne'] === '') === ($c['ro'] === ''), (string) $c['ro']);
    }
}

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
