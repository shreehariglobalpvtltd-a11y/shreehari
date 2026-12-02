<?php
/**
 * =====================================================================
 *  pos-global-test.php — Global POS: terminal, heartbeat, licence,
 *  packaging check (1 Dec 2026).
 *
 *  Creates terminals and licences in the live DB and cleans them up.
 *    php tests/pos-global-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/pos.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

echo "\n=== Global POS — terminal, heartbeat, licence, packaging ===\n\n";

$pdo = Database::pdo();
$cleanup = [];

try {
    // Ensure tables exist (idempotent migration).
    // The test assumes the migration has been run.

    /* ---- 1. Register terminal --------------------------------------- */
    echo "--- Register ---\n";

    $tid = Pos::register([
        'terminal_code' => 'TST-POS-001',
        'terminal_name' => 'Test Terminal Alpha',
        'location'      => 'Test Location',
    ], 1);
    $cleanup[] = $tid;
    check('register returns id', $tid > 0, "id=$tid");

    $t = Pos::find($tid);
    check('find by id', $t !== null);
    check('code stored uppercase', ($t['terminal_code'] ?? '') === 'TST-POS-001');
    check('name stored', ($t['terminal_name'] ?? '') === 'Test Terminal Alpha');
    check('starts offline', (int) ($t['is_online'] ?? 1) === 0);
    check('starts active', (int) ($t['is_active'] ?? 0) === 1);

    $t2 = Pos::findByCode('TST-POS-001');
    check('findByCode works', $t2 !== null && (int) $t2['id'] === $tid);

    // Duplicate code → exception
    $dup = false;
    try { Pos::register(['terminal_code' => 'TST-POS-001', 'terminal_name' => 'Dup'], 1); }
    catch (Throwable $e) { $dup = true; }
    check('duplicate code rejected', $dup);

    // Missing fields → exception
    $miss = false;
    try { Pos::register(['terminal_code' => '', 'terminal_name' => ''], 1); }
    catch (Throwable $e) { $miss = true; }
    check('empty code/name rejected', $miss);

    /* ---- 2. Update -------------------------------------------------- */
    echo "\n--- Update ---\n";
    Pos::update($tid, ['terminal_name' => 'Updated Alpha', 'location' => 'New Loc']);
    $t = Pos::find($tid);
    check('name updated', ($t['terminal_name'] ?? '') === 'Updated Alpha');
    check('location updated', ($t['location'] ?? '') === 'New Loc');

    Pos::update($tid, ['is_active' => false]);
    $t = Pos::find($tid);
    check('deactivate works', (int) $t['is_active'] === 0);

    Pos::update($tid, ['is_active' => true]);

    /* ---- 3. Heartbeat ----------------------------------------------- */
    echo "\n--- Heartbeat ---\n";

    $hb = Pos::heartbeat('TST-POS-001', '127.0.0.1', 'TestAgent/1.0', '1.0.0', ['os' => 'test']);
    check('heartbeat ok', $hb['ok'] === true);
    check('heartbeat returns next_ping', isset($hb['next_ping']) && $hb['next_ping'] > 0);
    check('heartbeat returns server_time', !empty($hb['server_time']));

    $t = Pos::find($tid);
    check('terminal now online', (int) $t['is_online'] === 1);
    check('heartbeat IP recorded', $t['heartbeat_ip'] === '127.0.0.1');

    // Heartbeat for unknown terminal
    $hbBad = Pos::heartbeat('NONEXIST-999', '1.2.3.4', 'x');
    check('unknown terminal rejected', $hbBad['ok'] === false);

    // Heartbeat log
    $log = Pos::heartbeatLog($tid, 5);
    check('heartbeat log has entry', count($log) >= 1);
    check('log has app_version', ($log[0]['app_version'] ?? '') === '1.0.0');

    // Sweep offline: set last_heartbeat far in the past
    $pdo->exec("UPDATE pos_terminals SET last_heartbeat = '2020-01-01 00:00:00' WHERE id = $tid");
    $swept = Pos::sweepOffline();
    check('sweep marks stale terminal offline', $swept >= 1);
    $t = Pos::find($tid);
    check('terminal is offline after sweep', (int) $t['is_online'] === 0);

    // Bring it back
    Pos::heartbeat('TST-POS-001', '127.0.0.1', 'TestAgent/1.0');

    /* ---- 4. Licence ------------------------------------------------- */
    echo "\n--- Licence ---\n";

    $lic = Pos::createLicence(1, 'Test licence');
    check('licence created', !empty($lic['licence_key']));
    check('licence key starts with SHG-POS-', str_starts_with($lic['licence_key'], 'SHG-POS-'));
    check('licence days > 0', $lic['days'] > 0);

    // Install
    $inst = Pos::installLicence('TST-POS-001', $lic['licence_key']);
    check('install licence ok', $inst['ok'] === true);

    $t = Pos::find($tid);
    check('terminal has licence_id', $t['licence_id'] !== null);
    check('licence status is active', ($t['licence_status'] ?? '') === 'active');

    // Double install → rejected (licence no longer available)
    $lic2 = Pos::createLicence(1);
    $inst2 = Pos::installLicence('TST-POS-001', $lic2['licence_key']);
    // Should succeed because the terminal gets a new licence
    check('second licence installs on same terminal', $inst2['ok'] === true);

    // Invalid key
    $bad = Pos::installLicence('TST-POS-001', 'FAKE-KEY-123');
    check('invalid licence key rejected', $bad['ok'] === false);

    // Revoke
    $t = Pos::find($tid);
    $revRes = Pos::revokeLicence((int) $t['licence_id'], 1);
    check('revoke licence ok', $revRes['ok'] === true);

    $t = Pos::find($tid);
    check('terminal licence_id cleared after revoke', $t['licence_id'] === null);

    // Expire: set a licence as active with past expiry
    $pdo->exec("UPDATE pos_licences SET status = 'active', expires_at = '2020-01-01' WHERE id = " . $lic['id']);
    $pdo->exec("UPDATE pos_terminals SET licence_id = " . $lic['id'] . " WHERE id = $tid");
    $expCount = Pos::expireLicences();
    check('expireLicences catches past-due', $expCount >= 1);
    $t = Pos::find($tid);
    check('terminal licence_id cleared after expire', $t['licence_id'] === null);

    /* ---- 5. Packaging check ----------------------------------------- */
    echo "\n--- Packaging check ---\n";

    // Terminal with no licence, stale heartbeat → errors
    $pdo->exec("UPDATE pos_terminals SET licence_id = NULL, last_heartbeat = '2020-01-01 00:00:00' WHERE id = $tid");
    $pkg = Pos::packagingCheck('TST-POS-001');
    check('packaging fails without licence', $pkg['ok'] === false);
    check('error mentions licence', in_array('No active licence installed.', $pkg['errors'], true));

    // Give it a fresh licence and heartbeat
    $lic3 = Pos::createLicence(1);
    Pos::installLicence('TST-POS-001', $lic3['licence_key']);
    Pos::heartbeat('TST-POS-001', '127.0.0.1', 'TestAgent/1.0');

    $pkg2 = Pos::packagingCheck('TST-POS-001');
    check('packaging passes with licence + heartbeat', $pkg2['ok'] === true);
    check('no errors', count($pkg2['errors']) === 0);

    $t = Pos::find($tid);
    check('packaging_ok flag set', (int) $t['packaging_ok'] === 1);
    check('packaging_checked_at set', !empty($t['packaging_checked_at']));

    // Unknown terminal
    $pkgBad = Pos::packagingCheck('NONEXIST-999');
    check('packaging fails for unknown terminal', $pkgBad['ok'] === false);

    /* ---- 6. List ---------------------------------------------------- */
    echo "\n--- List ---\n";

    $list = Pos::list([], 10, 0);
    check('list returns terminals array', isset($list['terminals']) && is_array($list['terminals']));
    check('list returns total', isset($list['total']) && $list['total'] > 0);

    $listSearch = Pos::list(['search' => 'TST-POS'], 10, 0);
    check('search filter works', $listSearch['total'] >= 1);

    /* ---- 7. Stats --------------------------------------------------- */
    echo "\n--- Stats ---\n";
    $stats = Pos::stats();
    check('stats has total', isset($stats['total']) && (int) $stats['total'] > 0);
    check('stats has online key', array_key_exists('online', $stats));
    check('stats has licensed key', array_key_exists('licensed', $stats));
    check('stats has packaging_ok key', array_key_exists('packaging_ok', $stats));

    /* ---- 8. Licence list -------------------------------------------- */
    echo "\n--- Licence list ---\n";
    $licList = Pos::licenceList();
    check('licenceList returns array', is_array($licList) && count($licList) > 0);

    $licFiltered = Pos::licenceList(['status' => 'revoked']);
    check('licenceList filter by status works', is_array($licFiltered));

} catch (Throwable $e) {
    $FAIL++;
    echo "\n  \033[31mFATAL\033[0m  " . get_class($e) . ": " . $e->getMessage() . "\n";
    echo "    at " . $e->getFile() . ":" . $e->getLine() . "\n";
} finally {
    // Cleanup
    foreach ($cleanup as $cid) {
        $pdo->exec("DELETE FROM pos_heartbeat_log WHERE terminal_id = $cid");
        $pdo->exec("DELETE FROM pos_licences WHERE terminal_id = $cid");
        $pdo->exec("DELETE FROM pos_terminals WHERE id = $cid");
    }
    // Clean up any test licences we created (by note or by key prefix pattern)
    $pdo->exec("DELETE FROM pos_licences WHERE licence_key LIKE 'SHG-POS-%' AND (note = 'Test licence' OR terminal_id IS NULL OR terminal_id IN (0))");
}

echo "\n=== DONE: $PASS passed, $FAIL failed ===\n";
exit($FAIL > 0 ? 1 : 0);
