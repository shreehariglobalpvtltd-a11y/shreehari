<?php
/**
 * =====================================================================
 *  Sajilo host snippet (2 Dec 2026, av1 item k) — Session B's contract §2.
 *  Included by admin/home.php and admin/smartbook.php with $sjRole set
 *  (mg3-p6: no longer by admin/agent-home.php - that is the agent's Wallet now). Prints NOTHING while sajilo_ui_on is off (or ?classic=1),
 *  so the old page is byte-identical (tests/av1-sajilo-host-test.php).
 *  Session B owns sajilo.css / 41-sajilo.js / 42-sajilo-staff.js; this file
 *  only places them and the data.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/sajilohome.php';

if (SajiloHome::on()):
    $sjRole = isset($sjRole) && is_string($sjRole) ? $sjRole : 'admin';
    $sjData = SajiloHome::build($sjRole);
?>
<link rel="stylesheet" href="<?= htmlspecialchars(admin_asset_url('assets/css/sajilo.css'), ENT_QUOTES, 'UTF-8') ?>">
<?php if ($sjRole === 'quick'): ?><style>main.wrap>#sjHome{order:0}</style><?php endif; ?>
<div id="sjHome" class="sj" data-role="<?= htmlspecialchars($sjRole, ENT_QUOTES, 'UTF-8') ?>"></div>
<script>window.SJ_HOME = <?= json_encode($sjData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_PARTIAL_OUTPUT_ON_ERROR) ?>;</script>
<script src="<?= htmlspecialchars(admin_asset_url('assets/js/41-sajilo.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php /* 4 Dec 2026 (ux2): 42-sajilo-staff.js loads 42-sajilo-<role>.js with ITS OWN query string - add the role file's time so a changed role file is fetched fresh */
    $sjRoleJs = dirname(__DIR__) . '/assets/js/42-sajilo-' . preg_replace('/[^a-z]/', '', $sjRole) . '.js'; ?>
<script src="<?= htmlspecialchars(admin_asset_url('assets/js/42-sajilo-staff.js') . (is_file($sjRoleJs) ? '&r=' . filemtime($sjRoleJs) : ''), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php
endif;
