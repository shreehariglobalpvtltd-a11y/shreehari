<?php
/**
 * admin/otp.php — OTP & AiSensy: one login-code system for every role, and the
 * registered (trusted) devices (30 Nov 2026, otp1).
 *
 * Owner: "AiSensy kinchhu — tyo din samma sab ready hos. API key box, template,
 * test OTP button." Three tabs:
 *   ⚙️ Setup    switches, AiSensy key + template, channel order, test numbers,
 *               "send a test code", AiSensy plan check. Super-admin edits;
 *               staff.manage may look.
 *   📱 Devices  every registered device (staff.manage; a super-admin's only by a
 *               super-admin) with Remove; everybody else sees only their own.
 *   📜 Log      otp_log (sent / failed / verified / skipped) - never a code.
 *
 * Nothing here prints the AiSensy key or a login code. Every POST is CSRF-
 * checked and audited.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/otpservice.php';
require_once INCLUDE_PATH . '/trusteddevices.php';
require_once INCLUDE_PATH . '/waauthotp.php';
require_once INCLUDE_PATH . '/aisensyauto.php';
require_once INCLUDE_PATH . '/loginevents.php';   // 1 Dec 2026 (otp2): login history
require_once INCLUDE_PATH . '/fblogin.php';        // 1 Dec 2026 (otp2): Continue with Facebook (name only)
require_once INCLUDE_PATH . '/waverify.php';
if (!class_exists('AiSensyAPI')) {
    require_once ROOT_PATH . '/whatsapp/aisensy.php';
}

$admin  = admin_boot('');
$me     = (int) ($admin['id'] ?? 0);
$isSa   = Auth::isSuperadmin();
$canMan = Auth::can('staff.manage');
$e      = static fn($v): string => Security::e((string) $v);
$flash  = null;
$testOut = null;

$tab = (string) ($_GET['tab'] ?? ($canMan ? 'setup' : 'devices'));
if (!in_array($tab, ['setup', 'devices', 'log', 'history'], true) || (!$canMan && $tab !== 'devices')) {
    $tab = 'devices';
}

$presets = [
    'aisensy,meta,free' => 'AiSensy → Meta → खुला च्याट (सिफारिस) · AiSensy first',
    'meta,aisensy,free' => 'Meta → AiSensy → खुला च्याट · Meta first',
    'free,aisensy,meta' => 'खुला च्याट → AiSensy → Meta · free window first (cheapest)',
    'free,meta,aisensy' => 'खुला च्याट → Meta → AiSensy',
];
$allRoles = ['superadmin', 'manager', 'accountant', 'operations', 'support', 'staff', 'counter', 'agent', 'scanner', 'official', 'viewer'];
$roleNp = ['superadmin' => 'सुपर एडमिन', 'manager' => 'म्यानेजर', 'accountant' => 'एकाउन्टेन्ट', 'operations' => 'अपरेसन', 'support' => 'सपोर्ट',
           'staff' => 'स्टाफ', 'counter' => 'काउन्टर', 'agent' => 'एजेन्ट', 'scanner' => 'स्क्यानर', 'official' => 'अफिस', 'viewer' => 'हेर्ने मात्र'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'फेरि प्रयास गर्नुहोस् · Session expired — please try again.'];
    } elseif (in_array($act, ['save', 'key', 'test', 'plan', 'meta_refresh', 'doors', 'wa_token', 'fb', 'tpl_auto'], true) && !$isSa) {
        $flash = ['bad', 'सुपर एडमिनले मात्र बदल्न मिल्छ · Only a super-admin can change this.'];
    } elseif ($act === 'save') {
        $old = [
            'otp_on' => OtpService::masterOn(), 'otp_customer_on' => OtpService::audienceOn('customer'),
            'otp_staff_on' => OtpService::audienceOn('staff'),
        ];
        foreach (['otp_on', 'otp_customer_on', 'otp_staff_on', 'otp_aisensy_on', 'otp_fail_open', 'otp_trust_skips_2fa', 'wa_auth_otp_on', 'otp_bot_code_on'] as $k) {
            Settings::set($k, !empty($_POST[$k]), 'bool', 'security', false);
        }
        $order = (string) ($_POST['otp_channel_order'] ?? OtpService::DEFAULT_ORDER);
        Settings::set('otp_channel_order', array_key_exists($order, $presets) ? $order : OtpService::DEFAULT_ORDER, 'string', 'security', false);
        Settings::set('otp_trust_days', max(0, min(3650, (int) ($_POST['otp_trust_days'] ?? 0))), 'int', 'security', false);   // 0 = permanent (otp3)
        Settings::set('otp_expiry_min', max(1, min(10, (int) ($_POST['otp_expiry_min'] ?? 5))), 'int', 'security', false);
        $tests = [];
        foreach (preg_split('/[,;\n]+/', (string) ($_POST['otp_test_phones'] ?? '')) ?: [] as $p) {
            $i = OtpService::intl($p);
            if ($i !== '') {
                $tests[] = $i;
            }
        }
        Settings::set('otp_test_phones', implode(',', array_slice(array_values(array_unique($tests)), 0, 10)), 'string', 'security', false);
        $tpl = strtolower(trim((string) ($_POST['aisensy_tpl_login_otp'] ?? '')));
        if ($tpl === '' || preg_match('/^[a-z0-9_]{1,512}$/', $tpl) === 1) {
            Settings::set('aisensy_tpl_login_otp', $tpl !== '' ? $tpl : OtpService::DEFAULT_AISENSY_TPL, 'string', 'whatsapp', false);
        }
        $roles = array_values(array_intersect($allRoles, array_map('strval', (array) ($_POST['roles'] ?? []))));
        // every role ticked = "all" (an empty list), so a new role later is covered too
        Settings::set('otp_staff_roles', count($roles) >= count($allRoles) ? [] : $roles, 'json', 'security', false);
        Logger::audit('otp.settings', 'setting', 'otp', $old, [
            'otp_on' => OtpService::masterOn(), 'customer' => OtpService::audienceOn('customer'), 'staff' => OtpService::audienceOn('staff'),
            'order' => Settings::getString('otp_channel_order', ''), 'tests' => count($tests),
        ], 'OTP settings saved by ' . (string) ($admin['username'] ?? ''));
        $flash = ['ok', 'सेभ भयो ✓ · Saved.'];
    } elseif ($act === 'key') {
        $key = trim((string) ($_POST['aisensy_api_key'] ?? ''));
        if ($key === '' || strlen($key) < 8 || strlen($key) > 400 || preg_match('/\s/', $key) === 1) {
            $flash = ['bad', 'API key मिलेन — AiSensy बाट पूरा copy गर्नुहोस् · That key does not look right.'];
        } else {
            Settings::set('aisensy_api_key', $key, 'string', 'whatsapp', false);
            Settings::set('aisensy_key_from_admin', true, 'bool', 'whatsapp', false);
            Logger::audit('otp.aisensy_key', 'setting', 'aisensy_api_key', null, null, 'AiSensy API key replaced on Admin -> OTP by ' . (string) ($admin['username'] ?? ''));
            AiSensyAuto::tick(true);   // ask AiSensy at once whether the plan is active
            $flash = ['ok', 'API key सेभ भयो ✓ — AiSensy प्लान जाँचियो (तल हेर्नुहोस्) · Key saved; plan checked below.'];
        }
    } elseif ($act === 'doors') {
        // 1 Dec 2026 (otp2): which staff roles open with mobile + WhatsApp code, and which with the number alone on their registered phone
        $door = array_values(array_diff(array_intersect($allRoles, array_map('strval', (array) ($_POST['door_roles'] ?? []))), Auth::OTP_DOOR_NEVER, Auth::OTP_DOOR_ROLES));
        $skip = array_values(array_diff(array_intersect($allRoles, array_map('strval', (array) ($_POST['skip_roles'] ?? []))), Auth::OTP_DOOR_NEVER));
        Settings::set('otp_door_roles', $door, 'json', 'security', false);
        Settings::set('otp_trusted_skip_roles', $skip, 'json', 'security', false);
        Settings::set('login_password_free_on', !empty($_POST['login_password_free_on']), 'bool', 'security', false);   // 1 Dec 2026 (otp3)
        Logger::audit('otp.door_roles', 'setting', 'otp_door_roles', null, ['door' => $door, 'skip' => $skip], 'Staff OTP door roles saved by ' . (string) ($admin['username'] ?? ''));
        $flash = ['ok', 'सेभ भयो ✓ · Saved.'];
    } elseif ($act === 'tpl_auto') {
        // 1 Dec 2026 (otp3): read AiSensy's templates now; an approved login template is used, none -> asked for
        $ta = OtpService::autoTemplate(true);
        $flash = [$ta['status'] === 'APPROVED' ? 'ok' : 'bad', 'Template: ' . $ta['name'] . ' — ' . $ta['status'] . ($ta['error'] !== '' ? ' · ' . $ta['error'] : '')];
    } elseif ($act === 'wa_token') {
        // 1 Dec 2026 (otp2): the AiSensy webhook token - without it every "hi VERIFY" login message from AiSensy is dropped
        Settings::set('aisensy_webhook_token', bin2hex(random_bytes(20)), 'string', 'whatsapp', false);
        Logger::audit('otp.aisensy_webhook_token', 'setting', 'aisensy_webhook_token', null, null, 'AiSensy webhook token (re)made by ' . (string) ($admin['username'] ?? ''));
        $flash = ['ok', 'नयाँ टोकन बन्यो — तलको URL AiSensy मा राख्नुहोस् · New token made: paste the URL below into AiSensy.'];
    } elseif ($act === 'fb') {
        $id  = preg_replace('/\D/', '', (string) ($_POST['fb_app_id'] ?? '')) ?? '';
        $sec = trim((string) ($_POST['fb_app_secret'] ?? ''));
        try {
            if ($id !== '' && (strlen($id) < 5 || strlen($id) > 25)) {
                throw new RuntimeException('App ID मिलेन · The App ID is a number from the Facebook app dashboard.');
            }
            Settings::set('fb_login_app_id', $id, 'string', 'security', false);
            if ($sec !== '') {
                FbLogin::setSecret($sec);
            }
            $want = !empty($_POST['fb_login_on']);
            Settings::set('fb_login_on', $want && FbLogin::configured(), 'bool', 'security', false);
            Logger::audit('otp.fb_login', 'setting', 'fb_login_on', null, ['on' => FbLogin::on(), 'app' => $id !== ''], 'Facebook login settings saved by ' . (string) ($admin['username'] ?? ''));
            $flash = $want && !FbLogin::configured()
                ? ['bad', 'App ID र App Secret दुवै चाहिन्छ — Facebook बन्द नै छ · Both App ID and App Secret are needed; Facebook stays off.']
                : ['ok', 'सेभ भयो ✓ · Saved.'];
        } catch (RuntimeException $ex) {
            $flash = ['bad', $ex->getMessage()];
        }
    } elseif ($act === 'plan') {
        $r = AiSensyAuto::tick(true);
        $flash = [$r['active'] ? 'ok' : 'bad', ($r['active'] ? 'AiSensy प्लान चालु छ ✓ · Plan ACTIVE' : 'AiSensy प्लान चालु छैन · Plan not active') . ' — ' . $r['why']];
    } elseif ($act === 'meta_refresh') {
        $r = WaAuthOtp::refresh();
        $flash = [$r['error'] === '' ? 'ok' : 'bad', 'Meta template ' . WaAuthOtp::NAME . ': ' . ($r['status'] !== '' ? $r['status'] : '—') . ($r['error'] !== '' ? ' · ' . $r['error'] : '')];
    } elseif ($act === 'test') {
        $intl = OtpService::intl((string) ($_POST['phone'] ?? ''), (string) ($_POST['cc'] ?? 'IN'));
        $only = (string) ($_POST['via'] ?? 'order');
        if ($intl === '') {
            $flash = ['bad', 'मोबाइल नम्बर मिलेन · Enter a valid mobile number.'];
        } elseif (!Security::rateLimit('otp_admin_test', (string) $me, 10, 600)) {
            $flash = ['bad', '१० मिनेटमा बढीमा १० टेस्ट · At most 10 tests in 10 minutes.'];
        } else {
            // a throwaway code: never stored, never shown here - check that it arrives on the phone
            $code = Security::numericCode(6);
            $testOut = OtpService::deliver($intl, $code, 'test', 'admin:' . $me, true,
                in_array($only, OtpService::CHANNELS, true) ? [$only] : null);
            OtpService::log('test_sent', 'test', $intl, $testOut['channel'], $testOut['sent'] ? 'ok' : 'failed', 'admin:' . $me);
            Logger::audit('otp.test', 'setting', 'otp', null, ['to' => OtpService::mask($intl), 'channel' => $testOut['channel'], 'sent' => $testOut['sent']], 'Test login code sent from Admin -> OTP');
            $flash = $testOut['sent']
                ? ['ok', '✅ ' . OtpService::mask($intl) . ' मा ' . strtoupper($testOut['channel']) . ' बाट टेस्ट कोड पठाइयो — फोनमा WhatsApp हेर्नुहोस् · Test code sent via ' . $testOut['channel'] . '.']
                : ['bad', '❌ कुनै बाटोबाट पठाउन सकिएन — तलको तालिका हेर्नुहोस् · Not delivered on any channel; see below.'];
        }
    } elseif ($act === 'revoke' || $act === 'revoke_all') {
        $id  = (int) ($_POST['id'] ?? 0);
        $row = $id > 0 ? Database::fetch('SELECT t.id, t.subject, t.subject_id, a.role FROM trusted_devices t LEFT JOIN admins a ON t.subject = \'staff\' AND a.id = t.subject_id WHERE t.id = :id', ['id' => $id]) : null;
        $own = $row !== null && $row['subject'] === 'staff' && (int) $row['subject_id'] === $me;
        $may = $row !== null && ($own || ($canMan && ((string) ($row['role'] ?? '') !== 'superadmin' || $isSa)));
        if (!$may) {
            $flash = ['bad', 'यो यन्त्र हटाउन मिल्दैन · You may not remove that device.'];
        } elseif ($act === 'revoke') {
            TrustedDevices::revoke($id, 'admin:' . $me, $own ? 'removed by the person' : 'removed by the office (' . (string) ($admin['username'] ?? '') . ')');
            $flash = ['ok', 'हटाइयो — त्यो यन्त्रमा अर्को पटक WhatsApp कोड चाहिन्छ · Removed: that device asks for the code next time.'];
        } else {
            $n = TrustedDevices::revokeAll((string) $row['subject'], (int) $row['subject_id'], 'admin:' . $me, 'all devices removed by ' . ($own ? 'the person' : 'the office'), $own);
            $flash = ['ok', $n . ' यन्त्र हटाइयो · ' . $n . ' device(s) removed.'];
        }
    }
}

TrustedDevices::expireIdle();
$plan   = AiSensyAuto::state();
$keyOn  = AiSensyAPI::apiKey() !== '';
$fromAd = Settings::getBool('aisensy_key_from_admin', false);
$stats  = $canMan ? OtpService::stats24h() : [];
$roles  = array_values(array_filter(array_map('strval', Settings::getArray('otp_staff_roles', []))));
$chLbl  = ['aisensy' => 'AiSensy', 'meta' => 'Meta (आफ्नै)', 'free' => 'खुला च्याट (फ्री)', 'sms' => 'SMS'];

admin_header('OTP & AiSensy · लगइन कोड', 'otp');
?>
<style>
.ot-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:0 0 14px}
.ot-tabs a{padding:9px 14px;border-radius:999px;border:1px solid var(--line);background:var(--card);font-weight:700;font-size:13.5px;text-decoration:none;color:var(--ink)}
.ot-tabs a.on{background:var(--blue,#1d4ed8);border-color:var(--blue,#1d4ed8);color:#fff}
.ot-note{font-size:13px;color:var(--mut);margin:0 0 12px;line-height:1.55}
.ot-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;margin:0 0 12px}
.ot-grid div{border:1px solid var(--line);border-radius:12px;padding:10px 12px;background:var(--card)}
.ot-grid b{display:block;font-size:11.5px;color:var(--mut)}
.ot-grid span{font-size:18px;font-weight:800}
.ot-sw{display:flex;gap:10px;align-items:flex-start;padding:10px 0;border-bottom:1px solid var(--line)}
.ot-sw input[type=checkbox]{width:22px;height:22px;flex:0 0 22px;margin-top:2px}
.ot-sw small{display:block;color:var(--mut);font-size:12.5px;line-height:1.45}
.ot-f{display:flex;flex-direction:column;gap:4px;margin:10px 0}
.ot-f input,.ot-f select{min-height:42px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);max-width:100%;font-size:15px}
.ot-row{display:flex;gap:8px;flex-wrap:wrap;align-items:end}
.ot-row .ot-f{flex:1 1 140px}
.ot-roles{display:flex;flex-wrap:wrap;gap:6px}
.ot-roles label{display:inline-flex;gap:6px;align-items:center;padding:6px 10px;border:1px solid var(--line);border-radius:999px;font-size:13px;min-height:36px}
.ot-big{font-size:16px;font-weight:800}
.ot-ok{color:var(--ok);font-weight:700}.ot-bad{color:var(--bad);font-weight:700}.ot-mut{color:var(--mut)}
.ot-steps{margin:0;padding-left:20px;line-height:1.7;font-size:14px}
.ot-here{display:inline-block;font-size:11px;font-weight:800;padding:2px 8px;border-radius:999px;background:var(--orange,#f97316);color:#fff;margin-left:4px}
form.ot-inline{display:inline}
.panel .btn,.panel button{min-height:42px}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>

<nav class="ot-tabs">
  <?php if ($canMan): ?><a href="?tab=setup" class="<?= $tab === 'setup' ? 'on' : '' ?>">⚙️ सेटअप · Setup</a><?php endif; ?>
  <a href="?tab=devices" class="<?= $tab === 'devices' ? 'on' : '' ?>">📱 दर्ता भएका यन्त्र · Devices</a>
  <?php if ($canMan): ?><a href="?tab=history" class="<?= $tab === 'history' ? 'on' : '' ?>">🕘 लगइन इतिहास · History</a><?php endif; ?>
  <?php if ($canMan): ?><a href="?tab=log" class="<?= $tab === 'log' ? 'on' : '' ?>">📜 लग · Log</a><?php endif; ?>
</nav>

<?php if ($tab === 'setup'): ?>
<div class="panel">
  <h2>🔐 अहिलेको अवस्था · Status</h2>
  <div class="ot-grid">
    <div><b>OTP प्रणाली · System</b><span class="<?= OtpService::masterOn() ? 'ot-ok' : 'ot-mut' ?>"><?= OtpService::masterOn() ? 'ON ✓' : 'OFF' ?></span></div>
    <div><b>टेस्ट नम्बर · Test numbers</b><span><?= count(OtpService::testPhones()) ?></span></div>
    <div><b>AiSensy key</b><span class="<?= $keyOn ? 'ot-ok' : 'ot-bad' ?>"><?= $keyOn ? 'राखिएको ✓' : 'छैन' ?></span></div>
    <div><b>AiSensy प्लान · Plan</b><span class="<?= $plan['active'] ? 'ot-ok' : 'ot-bad' ?>"><?= $plan['active'] ? 'चालु ✓' : 'बन्द' ?></span></div>
    <div><b>Meta template <?= $e(WaAuthOtp::NAME) ?></b><span class="<?= WaAuthOtp::ready() ? 'ot-ok' : 'ot-bad' ?>"><?= $e(WaAuthOtp::status() !== '' ? WaAuthOtp::status() : '—') ?></span></div>
    <div><b>२४ घण्टा · sent / failed</b><span><?= (int) ($stats['sent'] ?? 0) ?> / <?= (int) ($stats['send_failed'] ?? 0) ?></span></div>
    <div><b>कोड बिना खुल्यो · trusted</b><span><?= (int) ($stats['trusted_skip'] ?? 0) ?></span></div>
    <div><b>दर्ता यन्त्र · devices</b><span><?= count(TrustedDevices::listAll('', false, 1000)) ?></span></div>
  </div>
  <p class="ot-note">AiSensy जाँच: <?= $e($plan['why'] !== '' ? $plan['why'] : '—') ?><?= $plan['probe_at'] > 0 ? ' · ' . $e(date('d M H:i', $plan['probe_at'])) : '' ?>.
    Key: <?= $fromAd ? 'यो पेजबाट राखिएको · from this page' : 'सर्भर .env / पुरानो सेटिङ · server .env' ?>.</p>
  <?php if ($isSa): ?>
  <form method="post" class="ot-inline"><?= Security::csrfField() ?><input type="hidden" name="act" value="plan"><button class="btn alt" type="submit">🔄 AiSensy प्लान अहिले जाँच्नुहोस् · Check plan now</button></form>
  <form method="post" class="ot-inline"><?= Security::csrfField() ?><input type="hidden" name="act" value="meta_refresh"><button class="btn alt" type="submit">🔄 Meta template जाँच्नुहोस्</button></form>
  <?php endif; ?>
</div>

<?php $ta = OtpService::autoState(); ?>
<div class="panel">
  <h2>📄 लगइन कोड template (AiSensy) · OTP template</h2>
  <p class="ot-note">AiSensy प्लान चालु भएपछि हरेक ६ घण्टामा आफैं जाँचिन्छ: Approved "Authentication" template भेटियो भने त्यही प्रयोग हुन्छ; भेटिएन भने <b><?= $e(OtpService::DEFAULT_AISENSY_TPL) ?></b> दिनको एक पटक API बाट मागिन्छ।</p>
  <div class="ot-grid">
    <div><b>Template</b><span><?= $e($ta['name'] !== '' ? $ta['name'] : OtpService::aisensyTemplate()) ?></span></div>
    <div><b>अवस्था · Status</b><span class="<?= $ta['status'] === 'APPROVED' ? 'ot-ok' : 'ot-bad' ?>"><?= $e($ta['status'] !== '' ? $ta['status'] : '—') ?></span></div>
    <div><b>पछिल्लो जाँच · Checked</b><span><?= $ta['at'] > 0 ? $e(date('d M H:i', $ta['at'])) : '—' ?></span></div>
  </div>
  <?php if ($ta['error'] !== ''): ?><p class="ot-bad">⚠️ <?= $e($ta['error']) ?></p><?php endif; ?>
  <?php if ($isSa): ?><form method="post" class="ot-inline"><?= Security::csrfField() ?><input type="hidden" name="act" value="tpl_auto"><button class="btn alt" type="submit">🔄 Template अहिले जाँच्नुहोस् / बनाउनुहोस्</button></form><?php endif; ?>
</div>

<div class="panel">
  <h2>🧭 AiSensy किनेपछि के गर्ने · After buying AiSensy</h2>
  <ol class="ot-steps">
    <li>AiSensy मा <b>Authentication</b> template <b><?= $e(OtpService::aisensyTemplate()) ?></b> (भाषा English, "Copy code" बटन) Approved छ कि हेर्नुहोस्।</li>
    <li>AiSensy → Manage → API Key बाट <b>Project API password</b> copy गरेर तल "AiSensy API key" मा राख्नुहोस् (पुरानै छ भने नराखे पनि हुन्छ)।</li>
    <li>"🔄 AiSensy प्लान अहिले जाँच्नुहोस्" थिच्नुहोस् → <span class="ot-ok">चालु ✓</span> देखिनुपर्छ।</li>
    <li>"📲 टेस्ट कोड पठाउनुहोस्" मा आफ्नै नम्बर, बाटो <b>AiSensy मात्र</b> → फोनमा कोड आयो भने ✓।</li>
    <li>"OTP प्रणाली चालु" ✓ गरेर <b>सेभ</b>। बन्द गर्न त्यही ✓ हटाउनुहोस् — सबै पहिलेजस्तै हुन्छ।</li>
  </ol>
</div>

<div class="panel">
  <h2>⚙️ स्विच · Switches</h2>
  <form method="post">
    <?= Security::csrfField() ?><input type="hidden" name="act" value="save">
    <?php
    $sw = static function (string $k, bool $on, string $np, string $en) use ($e, $isSa): string {
        return '<label class="ot-sw"><input type="checkbox" name="' . $e($k) . '" value="1"' . ($on ? ' checked' : '') . ($isSa ? '' : ' disabled') . '><span><b>' . $e($np) . '</b><small>' . $e($en) . '</small></span></label>';
    };
    echo $sw('otp_on', OtpService::masterOn(), 'OTP प्रणाली चालु · OTP system ON', 'बन्द हुँदा केही फेरिँदैन (टेस्ट नम्बर बाहेक)। चालु: नयाँ फोन/कम्प्युटरमा एक पटक WhatsApp कोड, अनि त्यो यन्त्र दर्ता — फेरि कोड चाहिँदैन। · Off = nothing changes except test numbers.');
    echo $sw('otp_customer_on', OtpService::audienceOn('customer'), 'ग्राहक (वेबसाइट + S Hari Travel app)', 'Customers: the code proves the number once per phone; a registered phone signs in without a code. "Continue without code" still works when the code cannot be sent.');
    echo $sw('otp_staff_on', OtpService::audienceOn('staff'), 'स्टाफ, एजेन्ट, काउन्टर, एडमिन (S Hari Manage app)', 'Staff: password / PIN as now, plus one WhatsApp code on a NEW device. Super-admin: always on a new device.');
    echo $sw('otp_aisensy_on', Settings::getBool('otp_aisensy_on', true), 'AiSensy बाट पठाउने · Send via AiSensy', 'AiSensy Authentication template. Skipped automatically while the AiSensy plan is not active.');
    echo $sw('wa_auth_otp_on', Settings::getBool('wa_auth_otp_on', true), 'Meta (आफ्नै WhatsApp API) बाट पठाउने', 'Our own Meta template ' . WaAuthOtp::NAME . '.');
    echo $sw('otp_fail_open', Settings::getBool('otp_fail_open', true), 'कोड जान सकेन भने स्टाफलाई PIN/पासवर्डले नै खोल्न दिने (सिफारिस)', 'No lockout: when no channel can carry the code, staff sign in with password / PIN alone and the office gets a bell.');
    echo $sw('otp_bot_code_on', Settings::getBool('otp_bot_code_on', true), 'WhatsApp मा "code" लेखे बोटले कोड दिने (फ्री)', 'Customers write "code" / "कोड" / "OTP" to our WhatsApp - the bot answers with a login code in the chat they opened (no template cost).');
    echo $sw('otp_trust_skips_2fa', Settings::getBool('otp_trust_skips_2fa', false), '2FA भएका खातामा पनि दर्ता यन्त्रले कोड छोड्ने', 'Off (default) = an account with 2FA still gets a code at every sign-in, as before.');
    ?>
    <div class="ot-row">
      <label class="ot-f">पठाउने क्रम · Channel order
        <select name="otp_channel_order" <?= $isSa ? '' : 'disabled' ?>>
          <?php foreach ($presets as $k => $lbl): ?><option value="<?= $e($k) ?>"<?= implode(',', OtpService::order()) === $k ? ' selected' : '' ?>><?= $e($lbl) ?></option><?php endforeach; ?>
        </select></label>
      <label class="ot-f">AiSensy template नाम
        <input name="aisensy_tpl_login_otp" value="<?= $e(OtpService::aisensyTemplate()) ?>" maxlength="80" pattern="[a-z0-9_]+" <?= $isSa ? '' : 'disabled' ?>></label>
    </div>
    <div class="ot-row">
      <label class="ot-f">कोड कति मिनेट चल्ने · Code valid (min)
        <input type="number" name="otp_expiry_min" min="1" max="10" value="<?= OtpService::expiryMinutes() ?>" <?= $isSa ? '' : 'disabled' ?>></label>
      <label class="ot-f">यन्त्र कति दिन सम्झने (0 = सधैं, हटाउँदासम्म) · Device remembered (0 = permanent)
        <input type="number" name="otp_trust_days" min="0" max="3650" value="<?= TrustedDevices::trustDays() ?>" <?= $isSa ? '' : 'disabled' ?>></label>
    </div>
    <label class="ot-f">टेस्ट नम्बर (OTP बन्द हुँदा पनि यिनमा चल्छ) · Test numbers — comma separated, +977 for Nepal
      <input name="otp_test_phones" value="<?= $e(implode(', ', array_map(static fn(string $i): string => '+' . $i, OtpService::testPhones()))) ?>" placeholder="+91 98XXXXXXXX, +977 98XXXXXXXX" <?= $isSa ? '' : 'disabled' ?>></label>
    <div class="ot-f">स्टाफ भूमिका (सबै ✓ = सबै) · Staff roles covered
      <div class="ot-roles">
        <?php foreach ($allRoles as $r): ?>
          <label><input type="checkbox" name="roles[]" value="<?= $e($r) ?>"<?= ($roles === [] || in_array($r, $roles, true) || $r === 'superadmin') ? ' checked' : '' ?><?= $r === 'superadmin' || !$isSa ? ' disabled' : '' ?>><?= $e($roleNp[$r] ?? $r) ?></label>
        <?php endforeach; ?>
        <input type="hidden" name="roles[]" value="superadmin">
      </div>
    </div>
    <?php if ($isSa): ?><button class="btn" type="submit">💾 सेभ गर्नुहोस् · Save</button><?php endif; ?>
  </form>
</div>

<?php if ($isSa): ?>
<div class="panel">
  <h2>🔑 AiSensy API key</h2>
  <p class="ot-note">AiSensy → Manage → API Key को <b>Project API password</b>। यहाँ राखेपछि यो नै चल्छ (सर्भरको पुरानो key भन्दा पहिले)। Key कहिल्यै यो पेजमा देखिँदैन।</p>
  <form method="post" class="ot-row" autocomplete="off">
    <?= Security::csrfField() ?><input type="hidden" name="act" value="key">
    <label class="ot-f">नयाँ key · New key<input type="password" name="aisensy_api_key" autocomplete="new-password" required minlength="8" maxlength="400"></label>
    <button class="btn" type="submit">💾 Key सेभ</button>
  </form>
</div>

<div class="panel">
  <h2>📲 टेस्ट कोड पठाउनुहोस् · Send a test code</h2>
  <p class="ot-note">६ अङ्कको अस्थायी कोड जान्छ — कतै सेभ हुँदैन, यहाँ देखिँदैन। फोनमा आयो कि आएन मात्र हेर्नुहोस्।</p>
  <form method="post" class="ot-row">
    <?= Security::csrfField() ?><input type="hidden" name="act" value="test">
    <label class="ot-f" style="flex:0 0 110px">देश<select name="cc"><option value="IN">🇮🇳 +91</option><option value="NP">🇳🇵 +977</option></select></label>
    <label class="ot-f">मोबाइल<input name="phone" type="tel" inputmode="tel" maxlength="16" required placeholder="98XXXXXXXX"></label>
    <label class="ot-f">बाटो · Via<select name="via">
      <option value="order">क्रम अनुसार · in order</option>
      <option value="aisensy">AiSensy मात्र</option>
      <option value="meta">Meta मात्र</option>
      <option value="free">खुला च्याट मात्र (२४ घण्टा भित्र)</option>
    </select></label>
    <button class="btn" type="submit">📲 पठाउनुहोस्</button>
  </form>
  <?php if ($testOut !== null): ?>
  <div class="dt-wrap"><table class="dt card-table">
    <thead><tr><th>बाटो · Channel</th><th>नतिजा · Result</th><th>कारण · Why</th></tr></thead>
    <tbody><?php foreach ($testOut['tried'] as $t): ?>
      <tr><td data-label="Channel"><?= $e($chLbl[$t['channel']] ?? $t['channel']) ?></td>
          <td data-label="Result" class="<?= $t['ok'] ? 'ot-ok' : 'ot-bad' ?>"><?= $t['ok'] ? '✓ पठाइयो' : '✗' ?></td>
          <td data-label="Why"><?= $e($t['error'] !== '' ? $t['error'] : '—') ?></td></tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php
/* 1 Dec 2026 (otp2): WhatsApp "hi" login through AiSensy, staff doors, Facebook (name only) */
$whTok   = AiSensyAPI::config('AISENSY_WEBHOOK_TOKEN', 'aisensy_webhook_token');
$whUrl   = rtrim((string) (defined('APP_URL') ? APP_URL : ''), '/') . '/whatsapp/aisensy-webhook.php?token=' . rawurlencode($whTok);
$doorNow = array_values(array_filter(array_map('strval', Settings::getArray('otp_door_roles', []))));
$skipNow = array_values(array_filter(array_map('strval', Settings::getArray('otp_trusted_skip_roles', ['agent']))));
?>
<div class="panel">
  <h2>💬 WhatsApp "hi" लगइन (बोट) · WhatsApp-bot login</h2>
  <p class="ot-note">ग्राहक / स्टाफले "WhatsApp मा hi पठाउनुहोस्" थिच्छन् → <?= $e('+' . WaVerify::companyNumber()) ?> मा "hi VERIFY …" जान्छ → बोटले समात्छ → पर्खिरहेको स्क्रिन आफैं खुल्छ। नम्बर AiSensy मा भएपछि AiSensy ले सन्देश हामीलाई पठाउनुपर्छ — त्यसका लागि तलको URL AiSensy → Developer → Webhooks मा राख्नुहोस्।</p>
  <?php if ($whTok === ''): ?>
    <p class="ot-bad">⚠️ टोकन छैन — AiSensy बाट आएका "hi" सन्देश अहिले फालिन्छन् · No token: WhatsApp-hi messages from AiSensy are dropped.</p>
  <?php elseif ($isSa): ?>
    <label class="ot-f">AiSensy Webhook URL (copy गर्नुहोस्)<input readonly value="<?= $e($whUrl) ?>" onclick="this.select()"></label>
  <?php else: ?>
    <p class="ot-ok">✓ टोकन राखिएको छ · Token set (URL: super-admin only).</p>
  <?php endif; ?>
  <?php if ($isSa): ?>
  <form method="post" class="ot-inline"><?= Security::csrfField() ?><input type="hidden" name="act" value="wa_token"><button class="btn alt" type="submit" onclick="return <?= $whTok === '' ? 'true' : "confirm('नयाँ टोकन बनाउँदा पुरानो URL चल्दैन — AiSensy मा फेरि राख्नुपर्छ। ठीक छ?')" ?>">🔑 <?= $whTok === '' ? 'टोकन बनाउनुहोस् · Make token' : 'नयाँ टोकन · New token' ?></button></form>
  <?php endif; ?>
</div>

<div class="panel">
  <h2>🧑‍💼 स्टाफ: नम्बर + कोड · Staff number + code</h2>
  <p class="ot-note">एजेन्ट, काउन्टर, स्क्यानर सधैं मोबाइल + WhatsApp कोडले खोल्न सक्छन्। तल ✓ गरेका भूमिका पनि (OTP चालु हुँदा)। सुपर एडमिन, म्यानेजर, एकाउन्टेन्ट सधैं पासवर्ड / PIN + नयाँ फोनमा कोड। "दर्ता फोनमा नम्बर मात्र": एक पटक कोड हालेको आफ्नै फोनमा अर्को पटक कोड नै चाहिँदैन — आफ्नै फोन बोक्ने भूमिकालाई मात्र (साझा काउन्टर PC मा होइन)।</p>
  <form method="post">
    <?= Security::csrfField() ?><input type="hidden" name="act" value="doors">
    <div class="ot-f">मोबाइल + कोडले खोल्ने थप भूमिका · Extra roles for mobile + code
      <div class="ot-roles"><?php foreach (array_diff($allRoles, Auth::OTP_DOOR_NEVER, Auth::OTP_DOOR_ROLES) as $r): ?>
        <label><input type="checkbox" name="door_roles[]" value="<?= $e($r) ?>"<?= in_array($r, $doorNow, true) ? ' checked' : '' ?><?= $isSa ? '' : ' disabled' ?>><?= $e($roleNp[$r] ?? $r) ?></label>
      <?php endforeach; ?></div></div>
    <div class="ot-f">दर्ता फोनमा नम्बर मात्र (कोड बिना) · Number alone on their registered phone
      <div class="ot-roles"><?php foreach (array_diff($allRoles, Auth::OTP_DOOR_NEVER) as $r): ?>
        <label><input type="checkbox" name="skip_roles[]" value="<?= $e($r) ?>"<?= in_array($r, $skipNow, true) ? ' checked' : '' ?><?= $isSa ? '' : ' disabled' ?>><?= $e($roleNp[$r] ?? $r) ?></label>
      <?php endforeach; ?></div></div>
    <label class="ot-sw"><input type="checkbox" name="login_password_free_on" value="1"<?= Settings::getBool('login_password_free_on', false) ? ' checked' : '' ?><?= $isSa ? '' : ' disabled' ?>><span><b>पासवर्ड बिना — सबैलाई नम्बर + WhatsApp कोड · Password-free for every role</b><small>सुपर एडमिन, म्यानेजर, एकाउन्टेन्ट पनि मोबाइल + कोडले खुल्छन् (OTP चालु हुँदा)। पहिलो पटक कोड पछि त्यो फोन दर्ता हुन्छ। ⚠️ WhatsApp नम्बर हराए / अरूको हातमा गए खाता खुल्न सक्छ — फोनमा स्क्रिन लक राख्नुहोस्।</small></span></label>
    <?php if ($isSa): ?><button class="btn" type="submit">💾 सेभ</button><?php endif; ?>
  </form>
</div>

<div class="panel">
  <h2>📘 Facebook बाट (नाम मात्र) · Continue with Facebook</h2>
  <p class="ot-note">Facebook ले नाम मात्र दिन्छ — फोन नम्बर कहिल्यै दिँदैन। त्यसैले खाता सधैं मोबाइल + WhatsApp कोडले नै बन्छ; Facebook को नाम खाली नाममा मात्र राखिन्छ। Facebook id / token कतै सेभ हुँदैन।</p>
  <ol class="ot-steps">
    <li>developers.facebook.com → My Apps → Create app → <b>Consumer</b> (वा "Authenticate and request data from users") → नाम "S Hari Global"।</li>
    <li>App settings → Basic: Privacy Policy URL <b><?= $e(rtrim((string) (defined('APP_URL') ? APP_URL : ''), '/')) ?>/privacy-policy</b>, User data deletion <b><?= $e(rtrim((string) (defined('APP_URL') ? APP_URL : ''), '/')) ?>/data-deletion</b>, App domain <b>shreehariglobal.in</b>, icon, category Travel।</li>
    <li>Facebook Login → Settings → Valid OAuth Redirect URIs मा ठ्याक्कै यो: <b><?= $e(FbLogin::redirectUri()) ?></b></li>
    <li>App ID र App Secret (Basic मा "Show") यहाँ राख्नुहोस्, "चालु" ✓, सेभ। अनि app लाई <b>Live</b> मोडमा।</li>
  </ol>
  <form method="post" autocomplete="off">
    <?= Security::csrfField() ?><input type="hidden" name="act" value="fb">
    <div class="ot-row">
      <label class="ot-f">App ID<input name="fb_app_id" inputmode="numeric" value="<?= $e(FbLogin::appId()) ?>" <?= $isSa ? '' : 'disabled' ?>></label>
      <label class="ot-f">App Secret <?= FbLogin::appSecret() !== '' ? '<span class="ot-ok">(राखिएको ✓)</span>' : '' ?><input type="password" name="fb_app_secret" autocomplete="new-password" placeholder="<?= FbLogin::appSecret() !== '' ? '•••••• (नबदल्ने भए खाली)' : '' ?>" <?= $isSa ? '' : 'disabled' ?>></label>
    </div>
    <label class="ot-sw"><input type="checkbox" name="fb_login_on" value="1"<?= FbLogin::on() ? ' checked' : '' ?><?= $isSa ? '' : ' disabled' ?>><span><b>"Facebook बाट" बटन देखाउने · Show the button</b><small>App ID + Secret दुवै भएपछि मात्र चालु हुन्छ।</small></span></label>
    <?php if ($isSa): ?><button class="btn" type="submit">💾 सेभ</button><?php endif; ?>
  </form>
</div>

<?php elseif ($tab === 'devices'): ?>
<?php $devs = $canMan ? TrustedDevices::listAll((string) ($_GET['who'] ?? ''), !empty($_GET['all'])) : TrustedDevices::listFor('staff', $me); ?>
<div class="panel">
  <h2>📱 <?= $canMan ? 'दर्ता भएका यन्त्र · Registered devices' : 'मेरा यन्त्र · My devices' ?> (<?= count($devs) ?>)</h2>
  <p class="ot-note">एक पटक WhatsApp कोड हालेको फोन / कम्प्युटर। यहाँबाट हटाए त्यो यन्त्रमा अर्को पटक फेरि कोड चाहिन्छ। <?= TrustedDevices::trustDays() ?> दिन प्रयोग नभए आफैं हट्छ। फोनको MAC address वेबसाइट / app ले पढ्न मिल्दैन — त्यसैले हरेक यन्त्रलाई आफ्नै गोप्य ID दिइन्छ।</p>
  <?php if ($canMan): ?>
  <nav class="ot-tabs">
    <a href="?tab=devices" class="<?= ($_GET['who'] ?? '') === '' ? 'on' : '' ?>">सबै</a>
    <a href="?tab=devices&who=staff" class="<?= ($_GET['who'] ?? '') === 'staff' ? 'on' : '' ?>">स्टाफ / एजेन्ट</a>
    <a href="?tab=devices&who=customer" class="<?= ($_GET['who'] ?? '') === 'customer' ? 'on' : '' ?>">ग्राहक</a>
    <a href="?tab=devices&all=1&who=<?= $e((string) ($_GET['who'] ?? '')) ?>" class="<?= !empty($_GET['all']) ? 'on' : '' ?>">हटाइएका पनि</a>
  </nav>
  <?php endif; ?>
  <?php if ($devs === []): ?><p class="ot-mut">अहिलेसम्म कुनै यन्त्र छैन · No devices yet.</p><?php else: ?>
  <div class="dt-wrap"><table class="dt card-table">
    <thead><tr><?php if ($canMan): ?><th>व्यक्ति · Person</th><?php endif; ?><th>यन्त्र · Device</th><th>पहिलो · First</th><th>अन्तिम · Last used</th><th>अवस्था · State</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($devs as $d):
        $isMine = $d['subject'] === 'staff' && (int) $d['subject_id'] === $me;
        $may = $d['active'] && ($isMine || ($canMan && ($d['subject'] !== 'staff' || (string) ($d['role'] ?? '') !== 'superadmin' || $isSa))); ?>
      <tr>
        <?php if ($canMan): ?><td data-label="Person"><?= $e((string) ($d['person'] ?? '') !== '' ? $d['person'] : '#' . $d['subject_id']) ?> <span class="ot-mut">(<?= $e($d['subject'] === 'staff' ? ($d['role'] ?? 'staff') : 'ग्राहक') ?><?= $d['subject'] === 'customer' && !empty($d['handle']) ? ' · ' . $e(substr((string) $d['handle'], 0, 2) . '••••' . substr((string) $d['handle'], -3)) : '' ?>)</span></td><?php endif; ?>
        <td data-label="Device"><?= $e($d['label'] ?? '—') ?> · <span class="ot-mut"><?= $e($d['app'] ?? 'web') ?><?= !empty($d['ip_country']) ? ' · ' . $e($d['ip_country']) : '' ?></span><?= $d['current'] ? '<span class="ot-here">यही · this</span>' : '' ?></td>
        <td data-label="First"><?= $e(substr((string) $d['created_at'], 0, 16)) ?></td>
        <td data-label="Last used"><?= $e(substr((string) $d['last_seen_at'], 0, 16)) ?></td>
        <td data-label="State"><?= $d['active'] ? '<span class="ot-ok">✓ ' . $e($d['expires']) . ' सम्म</span>' : '<span class="ot-mut">हटाइयो · ' . $e((string) ($d['revoke_reason'] ?? '')) . '</span>' ?></td>
        <td data-label=""><?php if ($may): ?>
          <form method="post" class="ot-inline"><?= Security::csrfField() ?><input type="hidden" name="act" value="revoke"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button class="btn alt" type="submit">हटाउनुहोस् · Remove</button></form>
        <?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php elseif ($tab === 'history'): ?>
<?php
$hf = ['subject' => (string) ($_GET['who'] ?? ''), 'outcome' => (string) ($_GET['out'] ?? ''), 'phone' => (string) ($_GET['phone'] ?? '')];
$hist = LoginEvents::recent($hf, 300);
$howLbl = LoginEvents::HOW_LABELS;
?>
<div class="panel">
  <h2>🕘 लगइन इतिहास · Login history (<?= count($hist) ?>)</h2>
  <p class="ot-note">को, कहिले, कसरी (WhatsApp कोड / hi / दर्ता फोन / पासवर्ड …), कुन यन्त्र। नम्बर लुकाइएको; कोड कहिल्यै होइन।</p>
  <form method="get" class="ot-row">
    <input type="hidden" name="tab" value="history">
    <label class="ot-f">को<select name="who"><option value="">सबै</option><option value="customer"<?= $hf['subject'] === 'customer' ? ' selected' : '' ?>>ग्राहक</option><option value="staff"<?= $hf['subject'] === 'staff' ? ' selected' : '' ?>>स्टाफ</option></select></label>
    <label class="ot-f">नतिजा<select name="out"><option value="">सबै</option><option value="ok"<?= $hf['outcome'] === 'ok' ? ' selected' : '' ?>>✓ खुल्यो</option><option value="bad_code"<?= $hf['outcome'] === 'bad_code' ? ' selected' : '' ?>>✗ गलत कोड</option></select></label>
    <label class="ot-f">मोबाइल<input name="phone" type="tel" inputmode="tel" maxlength="16" value="<?= $e($hf['phone']) ?>" placeholder="98XXXXXXXX"></label>
    <button class="btn alt" type="submit">🔎 खोज्नुहोस्</button>
  </form>
  <div class="dt-wrap"><table class="dt card-table">
    <thead><tr><th>समय</th><th>को</th><th>कसरी</th><th>नतिजा</th><th>नम्बर</th><th>यन्त्र</th><th>IP</th></tr></thead>
    <tbody><?php foreach ($hist as $h): ?>
      <tr>
        <td data-label="When"><?= $e(substr((string) $h['created_at'], 5, 11)) ?></td>
        <td data-label="Who"><?= $e((string) ($h['person'] ?? '') !== '' ? $h['person'] : ($h['subject'] === 'customer' ? 'ग्राहक' : 'स्टाफ')) ?><?= (int) $h['subject_id'] > 0 ? ' <span class="ot-mut">#' . (int) $h['subject_id'] . ($h['role'] ? ' · ' . $e($h['role']) : '') . '</span>' : '' ?></td>
        <td data-label="How"><?= $e($howLbl[(string) $h['how']] ?? $h['how']) ?></td>
        <td data-label="Result" class="<?= $h['outcome'] === 'ok' ? 'ot-ok' : 'ot-bad' ?>"><?= $h['outcome'] === 'ok' ? '✓' : '✗ ' . $e($h['outcome']) ?></td>
        <td data-label="Number"><?= $e(($h['number_cc'] === 'NP' ? '+977 ' : ($h['number_cc'] === 'IN' ? '+91 ' : '')) . ($h['phone_mask'] ?? '—')) ?></td>
        <td data-label="Device"><?= $e($h['device_label'] ?? '') ?> <span class="ot-mut"><?= $e($h['app'] ?? '') ?></span></td>
        <td data-label="IP"><?= $e($h['ip'] ?? '') ?><?= !empty($h['ip_country']) ? ' · ' . $e($h['ip_country']) : '' ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
</div>

<?php else: ?>
<?php $log = OtpService::recent(150); ?>
<div class="panel">
  <h2>📜 पछिल्लो लग · Recent (<?= count($log) ?>)</h2>
  <p class="ot-note">कोड कहिल्यै लेखिँदैन — नम्बर पनि लुकाइएको। · Codes are never written; numbers are masked.</p>
  <div class="dt-wrap"><table class="dt card-table">
    <thead><tr><th>समय · When</th><th>के · Event</th><th>को · Who</th><th>नम्बर</th><th>बाटो</th><th>विवरण</th></tr></thead>
    <tbody><?php foreach ($log as $l): ?>
      <tr>
        <td data-label="When"><?= $e(substr((string) $l['created_at'], 5, 11)) ?></td>
        <td data-label="Event"><?= $e($l['event']) ?></td>
        <td data-label="Who"><?= $e($l['audience']) ?><?= $l['subject'] !== null ? ' · ' . $e($l['subject']) : '' ?></td>
        <td data-label="Number"><?= $e($l['phone_mask'] ?? '—') ?></td>
        <td data-label="Channel"><?= $e($chLbl[(string) ($l['channel'] ?? '')] ?? ($l['channel'] ?? '—')) ?></td>
        <td data-label="Detail"><?= $e($l['detail'] ?? '') ?></td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
</div>
<?php endif; ?>
<?php admin_footer();
