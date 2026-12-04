<?php
/**
 * admin/login-reset.php — EASY LOGIN: who signs in how, and "reset to FirstName@2026" (25 Nov 2026).
 *
 * Owner: "default password = pahilo naam@2026; user le chahe badalna milne; admin le request
 * pachhi reset garera pheri yei." Every staff account (agents, counters, staff, office - never the
 * superadmin) and every driver / conductor is listed with the code to type, and whether the
 * default still opens it. Reset = back to FirstName@2026 (the old password stops, the person's
 * open sessions / driver phones are signed out). Who: staff.manage + the credentials right
 * (Auth::mayEditCredentials). CSRF-checked, audited.
 *
 * 4 Dec 2026 (acct2, owner: "password management smooth, sajilo, simple, khulla"): ?id=<admins.id>
 * (the 🔑 button on admin/people.php) opens ONE person: name, code and role shown big to confirm,
 * then ONE big button "reset to FirstName@2026" (the same EasyLogin::resetAdmin, the same guards:
 * never the super-admin's account, never your own, only with the credentials right), and as the
 * second choice the existing "🔓 open code login for 1 h" (posted to admin/login-requests.php,
 * act=open, with its own guards and audit; back=reset brings the answer here). After a reset the
 * new password is shown large with a copy button and a WhatsApp link (wa.me with the text, the
 * same way agent-quick.php sends a new login). Big search box (56px), text >= 14px, fits 360px.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/codelogin.php';

$admin = admin_boot('staff.manage');
$me    = (int) ($admin['id'] ?? 0);
$may   = Auth::mayEditCredentials('staff.manage');
$isSa  = Auth::isSuperadmin();
$e     = static fn($v): string => Security::e((string) ($v ?? ''));
$flash = null;
$done  = null;   // 4 Dec 2026 (acct2): ['kind' => admin|driver, 'id' => int, 'pw' => string] after a reset

/* 4 Dec 2026 (acct2): the answer of "🔓 open code login" (admin/login-requests.php, back=reset). */
if (isset($_SESSION['shg_lr_flash']) && is_array($_SESSION['shg_lr_flash'])) {
    $lf    = $_SESSION['shg_lr_flash'];
    $flash = [((string) ($lf[0] ?? '')) === 'ok' ? 'ok' : 'err', (string) ($lf[1] ?? '')];
    unset($_SESSION['shg_lr_flash']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['err', 'यो पेज धेरै बेर खुला थियो — फेरि प्रयास गर्नुहोस्।'];
    } elseif (!$may) {
        $flash = ['err', 'यो काम मालिक (superadmin) ले मात्र गर्न मिल्छ · Only the owner can reset logins.'];
    } else {
        try {
            $kind = (string) ($_POST['kind'] ?? '');
            $id   = (int) ($_POST['id'] ?? 0);
            if ($kind === 'admin') {
                if ($id === $me) {
                    throw new RuntimeException('आफ्नै खाता यहाँबाट रिसेट हुँदैन · Not your own account.');
                }
                $pw = EasyLogin::resetAdmin($id, $me);
            } elseif ($kind === 'driver') {
                $pw = EasyLogin::resetDriver($id, $me);
            } else {
                throw new RuntimeException('Unknown account.');
            }
            $flash = ['ok', 'रिसेट भयो। अब पासवर्ड: ' . $pw . ' · Reset done. Password is now: ' . $pw];
            $done  = ['kind' => $kind, 'id' => $id, 'pw' => $pw];
        } catch (Throwable $ex) {
            $flash = ['err', $ex instanceof RuntimeException ? $ex->getMessage() : 'Reset failed.'];
        }
    }
}

$q    = trim((string) ($_GET['q'] ?? ''));
$pick = max(0, (int) ($_GET['id'] ?? 0));   // 4 Dec 2026 (acct2): one person, pre-filled
$hasDef = static function (string $t): bool {
    try { return (int) Database::scalar('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c', ['t' => $t, 'c' => 'pw_is_default'], 0) > 0; } catch (Throwable) { return false; }
};
$admins = Database::fetchAll(
    "SELECT id, username, full_name, phone, role, is_active" . ($hasDef('admins') ? ', pw_is_default' : '') . "
       FROM admins WHERE role <> 'superadmin' AND is_active = 1 ORDER BY role, full_name LIMIT 600"
);
$drivers = [];
try {
    $drivers = Database::fetchAll(
        "SELECT id, full_name, phone, role, is_active" . ($hasDef('drivers') ? ', pw_is_default' : '') . ", (pin_hash IS NOT NULL) AS has_pin
           FROM drivers WHERE is_active = 1 ORDER BY full_name LIMIT 400"
    );
} catch (Throwable) {
}
$match = static function (array $r) use ($q): bool {
    if ($q === '') {
        return true;
    }
    $hay = mb_strtolower(implode(' ', [$r['full_name'] ?? '', $r['username'] ?? '', $r['phone'] ?? '', $r['code'] ?? '']));
    return str_contains($hay, mb_strtolower($q));
};
foreach ($admins as &$a) {
    $a['code'] = CodeLogin::codeFor((int) $a['id']);
}
unset($a);
$admins  = array_values(array_filter($admins, $match));
$drivers = array_values(array_filter($drivers, $match));
$typed = static function (string $code): string {
    if (preg_match('/^SHG-S-0*(\d+)$/', $code, $m) === 1) {
        return $m[1] . ' (स्टाफ)';
    }
    if (preg_match('/^SHG-0*(\d+)$/', $code, $m) === 1) {
        return $m[1];
    }
    return $code;
};
$csrf = Security::csrfField();

/* ---- 4 Dec 2026 (acct2): the one person picked with ?id= --------------------------------- */
$roleNe = ['agent' => 'एजेन्ट · Agent', 'counter' => 'काउन्टर · Counter', 'superadmin' => 'मालिक · Owner', 'manager' => 'म्यानेजर · Manager',
           'accountant' => 'लेखा · Accountant', 'operations' => 'सञ्चालन · Operations', 'scanner' => 'स्क्यानर · Scanner', 'staff' => 'स्टाफ · Staff'];
$person = null;
if ($pick > 0) {
    $person = Database::fetch(
        "SELECT id, username, full_name, phone, role, is_active" . ($hasDef('admins') ? ', pw_is_default' : '') . " FROM admins WHERE id = :i LIMIT 1",
        ['i' => $pick]
    );
}
/** Why this person cannot be reset here ('' = they can). Mirrors the guards of the POST above and EasyLogin::resetAdmin. */
$blockWhy = static function (array $p) use ($me, $may): string {
    if ((int) $p['id'] === $me) {
        return 'own';
    }
    if ((string) $p['role'] === 'superadmin') {
        return 'owner';   // a super-admin's password is never reset through this office tool
    }
    if (!$may) {
        return 'nomay';
    }
    if (EasyLogin::defaultFor((string) $p['full_name']) === '') {
        return 'noname';
    }
    return '';
};
/** May the "🔓 open code login for 1 h" be offered? The same rule as login-requests.php's $mayIssue + its credentials gate. */
$mayOpen = static function (array $p) use ($me, $may, $isSa): bool {
    return $may && CodeLogin::ready() && (int) $p['id'] !== $me && (int) $p['is_active'] === 1
        && (in_array((string) $p['role'], Auth::OTP_DOOR_ROLES, true) || $isSa);
};

/* ---- 4 Dec 2026 (acct2): what to send after a reset --------------------------------------- */
$sent = null;   // ['name', 'code', 'how', 'pw', 'wa' => wa.me link]
if ($done !== null) {
    $row = $done['kind'] === 'admin'
        ? Database::fetch('SELECT id, full_name, username, phone FROM admins WHERE id = :i', ['i' => (int) $done['id']])
        : Database::fetch('SELECT id, full_name, phone FROM drivers WHERE id = :i', ['i' => (int) $done['id']]);
    $row = $row ?? ['id' => (int) $done['id'], 'full_name' => '', 'phone' => ''];
    $nm  = (string) (($row['full_name'] ?? '') ?: ($row['username'] ?? ''));
    if ($done['kind'] === 'admin') {
        $code = CodeLogin::codeFor((int) $done['id']);
        $how  = 'कोड · Code: ' . $typed($code) . ($typed($code) !== $code ? ' (' . $code . ')' : '') . ' वा मोबाइल · or mobile';
        $url  = appUrl('admin/login.php');
    } else {
        $code = (string) (int) $done['id'];
        $how  = 'नम्बर · No.: ' . $code . ' वा मोबाइल · or mobile';
        $url  = appUrl('driver/');
    }
    $to = '';
    try {
        require_once INCLUDE_PATH . '/teamportal.php';
        $p10 = TeamPortal::phone10((string) ($row['phone'] ?? ''));
        if ($p10 !== '' && $done['kind'] === 'admin') {
            $to = TeamPortal::intlFor($p10, ['id' => (int) $done['id'], 'phone' => $p10]);
        }
    } catch (Throwable) {
        $to = '';
    }
    $to  = (string) preg_replace('/\D+/', '', $to);
    $txt = '🔐 ' . Settings::getString('company_name', APP_NAME) . "\n" . $nm
         . "\nलगइन · Sign in: " . $url
         . "\n" . $how
         . "\nपासवर्ड · Password: " . $done['pw']
         . "\nभित्र गएपछि आफ्नै पासवर्ड बदल्नुहोस् · Please change it after you sign in.";
    // no country we can trust = WhatsApp opens the contact picker (never a guessed +91 / +977)
    $sent = ['name' => $nm, 'code' => $code, 'how' => $how, 'pw' => (string) $done['pw'],
             'wa' => 'https://wa.me/' . (strlen($to) >= 11 ? $to : '') . '?text=' . rawurlencode($txt)];
}

admin_header('Easy login · सजिलो लगइन', 'login-reset.php');
?>
<style>
/* 4 Dec 2026 (acct2): big, roomy, phone-first - text >= 14px, inputs 56px, buttons >= 48px. */
.lz{max-width:1100px;font-size:15px}
.lz h1{margin:0 0 6px;font-size:24px}
.lz .lz-help{font-size:15px;line-height:1.55;margin:0 0 12px}
.lz-find{display:grid;grid-template-columns:1fr auto;gap:10px;margin:0 0 14px}
.lz-find input{min-height:56px;font-size:18px;padding:0 16px;border:2px solid var(--line,#c9d3e3);border-radius:14px;background:var(--card,#fff);color:inherit;width:100%;box-sizing:border-box;min-width:0}
.lz-find button{min-height:56px;padding:0 18px;font-size:16px;font-weight:800;border-radius:14px;border:0;background:var(--navy,#0b2a6b);color:#fff;cursor:pointer}
.lz-msg{padding:14px 16px;border-radius:14px;font-weight:700;font-size:16px;margin:0 0 12px}
.lz-msg.ok{background:#e7f6ec;color:#0a6b3b}.lz-msg.err{background:#fdecec;color:#9b1c1c}
.lz-card{background:var(--card,#fff);border:1px solid var(--line,#dfe5ef);border-radius:18px;padding:18px;margin:0 0 16px;box-sizing:border-box}
.lz-who{display:flex;gap:14px;align-items:center;min-width:0}
.lz-who .sa-av{width:64px!important;height:64px!important;font-size:24px}
.lz-nm{font-size:24px;font-weight:900;line-height:1.2;overflow-wrap:anywhere}
.lz-meta{font-size:16px;color:var(--mut,#5c6b85);margin-top:2px;overflow-wrap:anywhere}
.lz-meta b{color:var(--ink,#0f172a)}
.lz-acts{display:grid;gap:12px;margin-top:16px}
.lz-acts form{margin:0}
.lz-big{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;min-height:60px;padding:8px 14px;border-radius:14px;font-size:17px;font-weight:800;text-align:center;text-decoration:none;cursor:pointer;box-sizing:border-box;border:2px solid transparent;line-height:1.3}
.lz-big.reset{background:#b45309;color:#fff}
.lz-big.open{background:#0a7a3e;color:#fff}
.lz-big.soft{background:var(--bg,#f6f8fc);color:var(--ink,#0f172a)!important;border-color:var(--line,#c9d3e3)}
.lz-big.wa{background:#25d366;color:#08331a!important}
.lz-note{font-size:14px;color:var(--mut,#5c6b85);line-height:1.5;margin:6px 2px 0}
.lz-stop{padding:14px;border-radius:14px;background:#fff4e0;color:#6b3f00;font-size:16px;font-weight:700;line-height:1.5}
.lz-pw{font:900 34px/1.2 ui-monospace,Consolas,monospace;letter-spacing:.04em;text-align:center;padding:16px 10px;border-radius:14px;background:#fff4d6;color:#5a3d00;margin:10px 0;overflow-wrap:anywhere;user-select:all}
.lz-res .lz-acts{grid-template-columns:1fr 1fr}
.lz-back{display:inline-flex;align-items:center;min-height:48px;font-size:16px;font-weight:700}
.lz h2{font-size:18px;margin:18px 0 8px}
.lz-t{width:100%;border-collapse:collapse;font-size:15px}
.lz-t th,.lz-t td{padding:8px 6px;border-bottom:1px solid var(--line,#eef1f6);text-align:left;vertical-align:middle}
.lz-t .btn,.lz-t a.lz-pick{min-height:48px;font-size:15px;padding:0 14px;display:inline-flex;align-items:center;border-radius:10px}
.lz-t a.lz-pick{font-weight:800;text-decoration:none;border:1.5px solid var(--line,#c9d3e3);color:var(--ink,#0f172a)}
.lz-t form{margin:0;display:inline-block}
.lz-t .pill{font-size:14px}
@media(max-width:640px){
  .lz-t thead{display:none}.lz-t tr{display:block;border-bottom:1px solid var(--line,#dfe5ef);padding:8px 0}.lz-t td{display:block;border:0;padding:3px 0}
  .lz-t td:last-child{display:flex;gap:8px;flex-wrap:wrap;margin-top:6px}
  .lz-res .lz-acts{grid-template-columns:1fr}
  .lz-find{grid-template-columns:1fr}
  .lz-nm{font-size:21px}.lz-pw{font-size:28px}
}
</style>
<div class="wrap lz">
  <h1>🔑 पासवर्ड / PIN · Password &amp; PIN</h1>
  <p class="muted lz-help">लगइन: मोड छान्नुहोस् → कोड (SHG-0001 = <b>1</b>) वा मोबाइल → पासवर्ड। सुरुको पासवर्ड <b>पहिलो नाम@<?= $e(EasyLogin::YEAR) ?></b> (जस्तै Ram@2026)। आफैँले बदलेपछि त्यो चल्दैन; यहाँ "रिसेट" थिचे फेरि पहिलो नाम@<?= $e(EasyLogin::YEAR) ?> हुन्छ।<?= EasyLogin::defaultOn() ? '' : ' <b style="color:#b42318">(अहिले default पासवर्ड बन्द छ: login_default_pw_on = 0)</b>' ?></p>
  <?php if ($flash !== null && !($done !== null && $flash[0] === 'ok')): ?><p class="lz-msg <?= $flash[0] === 'ok' ? 'ok' : 'err' ?>" role="status"><?= $e($flash[1]) ?></p><?php endif; ?>
  <?php if (!$may): ?><p class="muted lz-help">रिसेट मालिक (superadmin) ले मात्र गर्न मिल्छ — तपाईं सूची हेर्न सक्नुहुन्छ।</p><?php endif; ?>

  <?php if ($sent !== null): /* 4 Dec 2026 (acct2): the new password, large, to copy or send */ ?>
  <section class="lz-card lz-res" aria-live="polite">
    <div style="font-size:18px;font-weight:800">✅ रिसेट भयो · Reset done — <?= $e($sent['name']) ?></div>
    <div class="lz-meta"><?= $e($sent['how']) ?></div>
    <div class="lz-note" style="font-size:15px;margin-top:10px">नयाँ पासवर्ड · New password</div>
    <div class="lz-pw" id="lzPw"><?= $e($sent['pw']) ?></div>
    <div class="lz-acts">
      <button type="button" class="lz-big soft" data-copy="<?= $e($sent['pw']) ?>">📋 कपी गर्नुहोस् · Copy</button>
      <a class="lz-big wa" target="_blank" rel="noopener" href="<?= $e($sent['wa']) ?>">📲 WhatsApp मा पठाउनुहोस् · Send on WhatsApp</a>
    </div>
    <p class="lz-note">पुरानो पासवर्ड अब चल्दैन र उहाँका खुला लगइन बन्द भए। भित्र गएपछि आफ्नै पासवर्ड बदल्न भन्नुहोस् · The old password stopped and their open sessions were signed out. Ask them to change it after signing in.</p>
  </section>
  <?php endif; ?>

  <?php if ($pick > 0): /* 4 Dec 2026 (acct2): one person, pre-filled from admin/people.php */ ?>
    <?php if ($person === null): ?>
      <p class="lz-msg err">यो खाता भेटिएन · Account not found.</p>
    <?php else:
      $pNm   = (string) ($person['full_name'] ?: $person['username']);
      $pCode = CodeLogin::codeFor((int) $person['id']);
      $pDef  = EasyLogin::defaultFor((string) $person['full_name']);
      $why   = $blockWhy($person);
      $until = CodeLogin::ready() ? CodeLogin::openUntil((int) $person['id']) : ''; ?>
    <section class="lz-card" aria-label="को? · Who">
      <div class="lz-who">
        <?= StaffAvatar::html($person, 64, 'sa-av') ?>
        <div style="min-width:0">
          <div class="lz-nm"><?= $e($pNm) ?></div>
          <div class="lz-meta"><b class="mono"><?= $e($pCode) ?></b> · <?= $e($roleNe[(string) $person['role']] ?? ucfirst((string) $person['role'])) ?><?= (int) $person['is_active'] === 1 ? '' : ' · <b style="color:#9b1c1c">बन्द · Disabled</b>' ?></div>
          <div class="lz-meta">लगइनमा लेख्ने · Type at login: <b><?= $e($typed($pCode)) ?></b><?= (string) ($person['phone'] ?? '') !== '' ? ' · 📱 ' . $e($person['phone']) : '' ?></div>
          <div class="lz-meta">पासवर्ड अहिले · Password now: <?= EasyLogin::adminDefaultActive($person) && $pDef !== '' ? '<b>' . $e($pDef) . '</b>' : '<b>आफ्नै · their own</b>' ?></div>
          <?php if ($until !== ''): ?><div class="lz-meta" style="color:#0a6b3b;font-weight:800">🔓 कोड लगइन खुला · Code login open till <?= $e(date('H:i', strtotime($until) ?: time())) ?></div><?php endif; ?>
        </div>
      </div>

      <div class="lz-acts">
      <?php if ($why === 'own'): ?>
        <div class="lz-stop">आफ्नै खाता यहाँबाट रिसेट हुँदैन · Your own account is not reset here.</div>
        <a class="lz-big soft" href="/admin/change-password.php">🔑 मेरो पासवर्ड बदल्ने · Change my password</a>
      <?php elseif ($why === 'owner'): ?>
        <div class="lz-stop">🔒 मालिक (super-admin) को पासवर्ड यहाँबाट रिसेट हुँदैन · The owner's (super-admin) password is never reset here.</div>
      <?php elseif ($why === 'nomay'): ?>
        <div class="lz-stop">🔒 रिसेट मालिक (superadmin) ले मात्र गर्न मिल्छ · Only the owner can reset logins.</div>
      <?php elseif ($why === 'noname'): ?>
        <div class="lz-stop">पूरा नाम छैन, त्यसैले पासवर्ड बन्दैन — पहिले नाम राख्नुहोस् · No name to make the password from — add the name first.</div>
        <a class="lz-big soft" href="/admin/team-member.php?id=<?= (int) $person['id'] ?>">✏ विवरण · Details</a>
      <?php else: ?>
        <form method="post" action="?id=<?= (int) $person['id'] ?>" onsubmit="return confirm(<?= $e(json_encode($pNm . ' को पासवर्ड ' . $pDef . ' बनाउने? · Reset to ' . $pDef . '?', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)) ?>)">
          <?= $csrf ?><input type="hidden" name="kind" value="admin"><input type="hidden" name="id" value="<?= (int) $person['id'] ?>">
          <button class="lz-big reset" type="submit">↺ पासवर्ड <?= $e($pDef) ?> बनाउने · Reset password to <?= $e($pDef) ?></button>
        </form>
        <p class="lz-note">१ · पुरानो पासवर्ड बन्द हुन्छ र नयाँ पासवर्ड यहीँ ठूलो देखिन्छ — कपी वा WhatsApp गर्न सकिन्छ · The old password stops; the new one shows here, to copy or send on WhatsApp.</p>
      <?php endif; ?>
      <?php if ($why !== 'own' && $mayOpen($person)): ?>
        <form method="post" action="/admin/login-requests.php">
          <?= $csrf ?><input type="hidden" name="act" value="open"><input type="hidden" name="aid" value="<?= (int) $person['id'] ?>"><input type="hidden" name="back" value="reset">
          <button class="lz-big open" type="submit">🔓 कोड लगइन <?= (int) CodeLogin::OPEN_MIN ?> मिनेट खोल्ने · Open code login for <?= (int) CodeLogin::OPEN_MIN >= 60 && (int) CodeLogin::OPEN_MIN % 60 === 0 ? ((int) CodeLogin::OPEN_MIN / 60) . ' h' : (int) CodeLogin::OPEN_MIN . ' min' ?></button>
        </form>
        <p class="lz-note">२ · उहाँले आफ्नो कोड लेखेर आफ्नै PIN / pattern राख्नुहुन्छ — एक पटक मात्र, Office ले PIN देख्दैन · They type their code and choose their own PIN / pattern — one use; the office never sees the PIN.</p>
      <?php endif; ?>
        <a class="lz-big soft" href="/admin/team-member.php?id=<?= (int) $person['id'] ?>">✏ विवरण · Details</a>
      </div>
    </section>
    <?php endif; ?>
    <a class="lz-back" href="/admin/people.php">← एजेन्ट र स्टाफ · Agents &amp; staff</a> &nbsp; <a class="lz-back" href="/admin/login-reset.php">🔍 अरू खोज्ने · Find someone else</a>
  <?php else: ?>

  <form method="get" class="lz-find" role="search"><input name="q" type="search" value="<?= $e($q) ?>" placeholder="नाम, कोड वा मोबाइल · Name, code or mobile" aria-label="नाम, कोड वा मोबाइल · Name, code or mobile" autocomplete="off" enterkeyhint="search"><button type="submit">🔍 खोज्नुहोस् · Search</button></form>

  <h2>कर्मचारी, एजेन्ट, काउन्टर · Staff, agents, counters (<?= count($admins) ?>)</h2>
  <div style="overflow-x:auto"><table class="table lz-t" style="width:100%">
    <thead><tr><th>नाम</th><th>भूमिका</th><th>लगइनमा लेख्ने</th><th>मोबाइल</th><th>पासवर्ड</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($admins as $a): $def = EasyLogin::defaultFor((string) $a['full_name']); $on = EasyLogin::adminDefaultActive($a); ?>
      <tr>
        <td><b><?= $e($a['full_name'] ?: $a['username']) ?></b></td>
        <td><?= $e($a['role']) ?></td>
        <td><?= $e($typed((string) $a['code'])) ?></td>
        <td><?= $e($a['phone']) ?></td>
        <td><?= $on && $def !== '' ? '<span class="pill" style="background:#fff4e5;color:#7a4100">' . $e($def) . '</span>' : '<span class="muted">आफ्नै · own</span>' ?></td>
        <td><?php if ((int) $a['id'] !== $me): ?><a class="lz-pick" href="?id=<?= (int) $a['id'] ?>">👉 छान्ने · Open</a><?php endif; ?>
          <?php if ($may && (int) $a['id'] !== $me && $def !== ''): ?><form method="post" onsubmit="return confirm('<?= $e(($a['full_name'] ?: $a['username'])) ?> को पासवर्ड <?= $e($def) ?> मा रिसेट गर्ने?')"><?= $csrf ?><input type="hidden" name="kind" value="admin"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><button class="btn btn-sm" type="submit">↺ रिसेट</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>

  <h2>चालक, कन्डक्टर · Drivers &amp; conductors (<?= count($drivers) ?>)</h2>
  <div style="overflow-x:auto"><table class="table lz-t" style="width:100%">
    <thead><tr><th>नाम</th><th>भूमिका</th><th>लगइनमा लेख्ने</th><th>मोबाइल</th><th>पासवर्ड / PIN</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($drivers as $d): $def = EasyLogin::defaultFor((string) $d['full_name']); $on = EasyLogin::driverDefaultActive($d); ?>
      <tr>
        <td><b><?= $e($d['full_name']) ?></b></td>
        <td><?= $e($d['role']) ?></td>
        <td><?= (int) $d['id'] ?> वा मोबाइल</td>
        <td><?= $e($d['phone']) ?></td>
        <td><?= $on && $def !== '' ? '<span class="pill" style="background:#fff4e5;color:#7a4100">' . $e($def) . '</span>' : '' ?><?= (int) $d['has_pin'] === 1 ? ' <span class="muted">+ PIN</span>' : '' ?></td>
        <td><?php if ($may && $def !== ''): ?><form method="post" onsubmit="return confirm('<?= $e($d['full_name']) ?> लाई <?= $e($def) ?> मा रिसेट गर्ने? उसको फोन app बाट बाहिरिन्छ।')"><?= $csrf ?><input type="hidden" name="kind" value="driver"><input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button class="btn btn-sm" type="submit">↺ रिसेट</button></form><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<script>
/* 4 Dec 2026 (acct2): one-tap copy of the new password (a prompt to copy by hand where the clipboard is blocked). */
document.querySelectorAll('[data-copy]').forEach(function (b) {
  b.addEventListener('click', function () {
    var t = b.getAttribute('data-copy') || '';
    var ok = function () { b.textContent = '✅ कपी भयो · Copied'; };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(t).then(ok, function () { window.prompt('Copy', t); }); }
    else { window.prompt('Copy', t); }
  });
});
</script>
<?php
admin_footer();
