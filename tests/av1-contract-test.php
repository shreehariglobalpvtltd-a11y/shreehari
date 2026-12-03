<?php
/**
 * =====================================================================
 *  av1-contract-test.php — api/v2/routes.php and docs/api-v2/openapi.yaml
 *  agree (2 Dec 2026, Session A Part 1). No database, no server.
 *
 *   - every route in routes.php is an operation in the yaml (same method,
 *     same path, same operationId) and the other way round, except the
 *     yaml operations marked x-status: draft (the Part 2 contract);
 *   - every routed operation names its switch, roles and a Nepali example;
 *   - each route's handler file + function exist;
 *   - every error code thrown in api/v2 + includes/apiv2.php is in
 *     ApiV2::ERRORS and in docs/api-v2/ERRORS.md;
 *   - every examples/<operationId>.json is a valid success envelope.
 *
 *     php -c .claude/php-dev.ini tests/av1-contract-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('SHG_APP', true);
$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/apiv2.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . $extra : '') . "\n"; }
}

$routes = require $ROOT . '/api/v2/routes.php';
$yaml = (string) file_get_contents($ROOT . '/docs/api-v2/openapi.yaml');

/* A small reader for the one shape this file uses: "  /path:" then "    get:" then
   "      operationId: x" ... "      x-status: draft". Enough for a guard; no YAML library. */
$ops = [];
$inPaths = false; $path = null; $method = null;
/* Parts 2-6 (3 Dec 2026): a part may keep its paths in docs/api-v2/paths.d/<part>.yaml - lines
   shaped exactly like the ones under 'paths:' here ('  /path:' ...). Read after the main file,
   so a fragment that routes a Part 2 draft replaces the draft entry. */
$yamlLines = preg_split('/\r?\n/', $yaml);
foreach (glob($ROOT . '/docs/api-v2/paths.d/*.yaml') ?: [] as $frag) {
    $yamlLines[] = 'paths:';
    foreach (preg_split('/\r?\n/', (string) file_get_contents($frag)) as $fl) { $yamlLines[] = $fl; }
    $yamlLines[] = 'end-of-fragment:';
}
foreach ($yamlLines as $line) {   // not \R: without /u it also splits on a 0x85 byte inside Devanagari
    if (preg_match('/^paths:\s*$/', $line)) { $inPaths = true; continue; }
    if ($inPaths && preg_match('/^\S/', $line)) { $inPaths = false; }
    if (!$inPaths) { continue; }
    if (preg_match('/^  ("?)(\/[^":]*)\1:\s*$/', $line, $m)) { $path = $m[2]; $method = null; continue; }
    if ($path !== null && preg_match('/^    (get|post|put|patch|delete):\s*$/', $line, $m)) {
        $method = strtoupper($m[1]);
        $ops["$method $path"] = ['op' => '', 'draft' => false, 'switch' => '', 'roles' => false, 'ne' => false];
        continue;
    }
    if ($method === null) { continue; }
    $k = "$method $path";
    if (preg_match('/^      operationId:\s*(\S+)/', $line, $m)) { $ops[$k]['op'] = $m[1]; }
    if (preg_match('/^      x-status:\s*draft/', $line)) { $ops[$k]['draft'] = true; }
    if (preg_match('/^      x-switch:\s*(\S+)/', $line, $m)) { $ops[$k]['switch'] = $m[1]; }
    if (preg_match('/^      x-roles:/', $line)) { $ops[$k]['roles'] = true; }
    if (preg_match('/^      x-example-ne:\s*\S/', $line)) { $ops[$k]['ne'] = true; }
}
check('openapi.yaml parsed (' . count($ops) . ' operations)', count($ops) >= 20);
check('openapi 3.1', str_contains($yaml, 'openapi: "3.1.0"'));
foreach (['cookieSession', 'bearer', 'driverToken'] as $sch) {
    check("securityScheme $sch", (bool) preg_match('/^    ' . $sch . ':/m', $yaml));
}
foreach (['Envelope', 'Error', 'Meta'] as $sch) {
    check("schema $sch", (bool) preg_match('/^    ' . $sch . ':/m', $yaml));
}

foreach ($routes as $key => $r) {
    check("route $key is in the yaml", isset($ops[$key]));
    if (!isset($ops[$key])) { continue; }
    check("route $key operationId = {$r['op']}", $ops[$key]['op'] === $r['op'], $ops[$key]['op']);
    check("route $key not a draft in the yaml", !$ops[$key]['draft']);
    $want = (string) ($r['switch'] ?? 'api_v2_on');
    check("route $key x-switch = $want", $ops[$key]['switch'] === $want, $ops[$key]['switch']);
    check("route $key has x-roles + x-example-ne", $ops[$key]['roles'] && $ops[$key]['ne']);
    $file = $ROOT . '/api/v2/h/' . $r['file'];
    check("route $key handler file {$r['file']}", is_file($file));
    $src = is_file($file) ? (string) file_get_contents($file) : '';
    check("route $key handler v2_{$r['fn']}()", (bool) preg_match('/function v2_' . preg_quote($r['fn'], '/') . '\(/', $src));
    check("route $key auth is known", in_array($r['auth'] ?? '', ['public', 'any', 'customer', 'staff', 'driver'], true));
    check("route $key has a rate pair", is_array($r['rate'] ?? null) && count($r['rate']) === 2);
}
foreach ($ops as $key => $o) {
    if ($o['draft']) { continue; }
    check("yaml $key is routed", isset($routes[$key]));
}
/* cb1 (3 Dec 2026): counted in openapi.yaml itself - a paths.d fragment that routes a draft
   replaces its entry above, so counting after the fragments would fail as Part 2 gets built. */
$drafts = preg_match_all('/^      x-status:\s*draft/m', $yaml);
check('Part 2 drafts are in the yaml (' . $drafts . ')', $drafts >= 10);

/* error codes */
$errMd = (string) @file_get_contents($ROOT . '/docs/api-v2/ERRORS.md');
$thrown = [];
foreach (array_merge(glob($ROOT . '/api/v2/h/*.php') ?: [], [$ROOT . '/api/v2/index.php', $ROOT . '/includes/apiv2.php', $ROOT . '/includes/apitokens.php']) as $f) {
    preg_match_all("/(?:fail|ApiV2Error)\\(\\s*'([A-Z_]+)'/", (string) file_get_contents($f), $m);
    foreach ($m[1] as $c) { $thrown[$c] = true; }
    preg_match_all("/'fail' => '([A-Z_]+)'/", (string) file_get_contents($f), $m);
    foreach ($m[1] as $c) { $thrown[$c] = true; }
}
foreach (array_keys($thrown) as $c) {
    if ($c === 'REFRESH_EXPIRED') { continue; }   // internal marker, answered as TOKEN_EXPIRED
    check("error $c is in ApiV2::ERRORS", isset(ApiV2::ERRORS[$c]));
}
foreach (ApiV2::ERRORS as $c => [$status, $ne, $en]) {
    check("ERRORS.md lists $c ($status)", (bool) preg_match('/\|\s*`' . $c . '`\s*\|\s*' . $status . '\s*\|/', $errMd));
    check("$c has Nepali + English", $ne !== '' && $en !== '' && preg_match('/\p{Devanagari}/u', $ne) === 1);
}

/* examples */
foreach (glob($ROOT . '/docs/api-v2/examples/*.json') ?: [] as $f) {
    $j = json_decode((string) file_get_contents($f), true);
    $op = basename($f, '.json');
    $known = in_array($op, array_column($ops, 'op'), true);
    check("example $op is a success envelope of a known operation", is_array($j) && ($j['ok'] ?? null) === true && array_key_exists('data', $j) && $known);
}

echo "\nPASSED: $PASS  FAILED: $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
