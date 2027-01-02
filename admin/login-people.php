<?php
/**
 * admin/login-people.php - who can sign in with mobile + date of birth, who still lacks one, and the switch (li1, 2 Jan 2027).
 * Superadmin only. A number or a date that is saved is never shown again here: "छ" or "छैन". The rule: includes/doblogin.php.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/doblogin.php';
$admin = admin_boot('bookings.view');
if (!Auth::isSuperadmin()) { http_response_code(403); exit('Superadmin only.'); }
$e  = static fn($v): string => Security::e((string) $v);
$me = (int) $admin['id'];
$ok = ''; $bad = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Security::requireCsrf();
    $s = static fn(string $k): string => is_scalar($_POST[$k] ?? null) ? trim((string) $_POST[$k]) : '';
    if ($s('do') === 'switch') {
        $on = $s('on') === '1';
        if ($on && ($why = DobLogin::notReady($me)) !== '') {
            $bad = $why;
        } else {
            Settings::set('login_dob_on', $on ? '1' : '0', 'bool', 'security');
            Settings::flush();
            Logger::audit('admin.login.dob_switch', 'settings', 'login_dob_on', null, ['on' => $on], 'mobile + date of birth sign-in ' . ($on ? 'on' : 'off'));
            $ok = $on ? 'नयाँ लगइन खुल्यो।' : 'नयाँ लगइन बन्द भयो। पुरानै तरिका चल्छ।';
        }
    } elseif ($s('do') === 'save') {
        $r = DobLogin::save((int) $s('id'), DobLogin::date($s('dd'), $s('mm'), $s('yy')) ?: 'x', $s('mob'), $s('cc'), $me);
        $r['ok'] ? $ok = 'सेभ भयो।' : $bad = (string) $r['error'];
    }
}
$all  = DobLogin::everyone();
$on   = DobLogin::on();
$miss = array_values(array_filter($all, static fn(array $p): bool => !DobLogin::complete($p)));
$done = array_values(array_filter($all, static fn(array $p): bool => DobLogin::complete($p)));
$role = ['superadmin' => 'एडमिन', 'manager' => 'म्यानेजर', 'agent' => 'एजेन्ट', 'counter' => 'काउन्टर', 'scanner' => 'स्क्यानर'];
$row  = static function (array $p) use ($e, $role): string {
    $t = static fn(bool $b, string $n): string => '<i class="' . ($b ? 'ok' : 'no') . '">' . $n . ($b ? ' छ' : ' छैन') . '</i>';
    return '<details class="rw"><summary><b>' . $e($p['name']) . '</b><small>' . $e(($role[$p['role']] ?? 'स्टाफ') . ($p['place'] !== '' ? ' · ' . $p['place'] : '')) . ' · ' . $t($p['phone'], 'मोबाइल') . ' · ' . $t($p['dob'], 'जन्म मिति')
        . ($p['role'] === 'superadmin' && DobLogin::superPin() ? ' · ' . $t($p['pin'], 'PIN') : '') . '</small></summary><form method="post" autocomplete="off">' . Security::csrfField()
        . '<input type="hidden" name="do" value="save"><input type="hidden" name="id" value="' . $p['id'] . '"><label>देश<select name="cc"><option value="91">🇮🇳 +91</option><option value="977">🇳🇵 +977</option></select></label>'
        . '<label class="g">मोबाइल<input name="mob" inputmode="numeric" maxlength="14" required></label><label>गते<input name="dd" inputmode="numeric" maxlength="2" size="2" required></label><label>महिना<input name="mm" inputmode="numeric" maxlength="2" size="2" required></label><label>साल (AD)<input name="yy" inputmode="numeric" maxlength="4" size="4" required></label><button>सेभ</button></form></details>';
};
admin_header('लगइन: मोबाइल र जन्म मिति', 'login-people');
?>
<style>.lp{max-width:820px;margin:0 auto}.lp .c{border:1px solid var(--line,#dfe5ef);border-radius:16px;background:var(--card,#fff);padding:14px 16px;margin:0 0 14px}.lp h2{margin:0 0 6px;font-size:18px}.lp .rw{border-top:1px solid var(--line,#e6ebf3)}.lp summary{min-height:52px;padding:8px 0;cursor:pointer}.lp summary b{overflow-wrap:anywhere}.lp summary small{display:block;font-size:13px}.lp i{font-style:normal;font-weight:700}.lp .ok{color:#0B7A3B}.lp .no{color:#B3261E}:root[data-theme=dark] .lp .ok{color:#6fdc9c}:root[data-theme=dark] .lp .no{color:#ff9d94}.lp form{display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;padding:0 0 14px}.lp label{font-size:13px}.lp .g{flex:1;min-width:150px}.lp input,.lp select{display:block;width:100%;height:46px;font-size:16px;border:1.5px solid var(--line,#ccd5e3);border-radius:10px;padding:0 10px;background:transparent;color:inherit}.lp button{min-height:46px;border:0;border-radius:11px;padding:0 20px;font-weight:700;background:#0A2A5E;color:#fff;cursor:pointer}</style>
<div class="lp">
<?php if ($ok !== ''): ?><p class="c ok" role="status">✅ <?= $e($ok) ?></p><?php endif; if ($bad !== ''): ?><p class="c no" role="alert"><?= $e($bad) ?></p><?php endif; ?>
<div class="c"><h2><?= $on ? '🟢 नयाँ लगइन खुला छ' : '⚪ नयाँ लगइन बन्द छ' ?></h2><p>नाम छान्ने, मोबाइल नम्बर र जन्म मिति हाल्ने। नयाँ उपकरणमा खोल्दा पुरानो उपकरण बन्द हुन्छ। पुरानो PIN र पासवर्ड पनि चल्छ।</p>
<form method="post"><?= Security::csrfField() ?><input type="hidden" name="do" value="switch"><input type="hidden" name="on" value="<?= $on ? 0 : 1 ?>"><button><?= $on ? 'बन्द गर्ने' : 'खोल्ने' ?></button></form>
<p><a href="/admin/sessions.php">खुला उपकरण हेर्ने, बन्द गर्ने</a> · <a href="/admin/staff.php">मान्छे थप्ने, रोक्ने</a></p></div>
<div class="c"><h2 class="<?= $miss === [] ? 'ok' : 'no' ?>"><?= $miss === [] ? 'सबैको विवरण पूरा छ' : 'विवरण बाँकी: ' . count($miss) . ' जना' ?></h2><?php if ($miss !== []): ?><p>यिनीहरूको नाम नयाँ लगइनमा देखिँदैन। तबसम्म पुरानै तरिकाले खुल्छ।</p><?php endif; ?><?= implode('', array_map($row, $miss)) ?></div>
<?php if ($done !== []): ?><div class="c"><h2>पूरा भएका: <?= count($done) ?> जना</h2><?= implode('', array_map($row, $done)) ?></div><?php endif; ?>
</div>
<?php admin_footer();
