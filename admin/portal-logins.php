<?php
/**
 * admin/portal-logins.php - the office sets who signs in at which counter (25 Dec 2026).
 *
 * Owner: "admin le set gardin milyo mobile number ra password, no otp for agent; rajkot, amd,
 * surat, mehsana, nepalgunj ko lagi specific login portal". One page: every counter with its own
 * link and its people, one small form per person (mobile, counter, password), a form for a new
 * person, and the switch that opens the portals. Rules: includes/portal.php.
 *
 * Who: staff.manage sees it; only the credentials right (Auth::mayEditCredentials) changes a login;
 * only a superadmin turns the portals on or off. Agents, counters and scanners only - an office
 * account is never listed or changed here. CSRF-checked, audited; a password is shown once, right
 * after it is set, and never stored in the clear.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/teamportal.php';

$admin = admin_boot('staff.manage');
$me    = (int) ($admin['id'] ?? 0);
$may   = Auth::mayEditCredentials('staff.manage');
$isSa  = Auth::isSuperadmin();
$e     = static fn($v): string => Security::e((string) ($v ?? ''));
$flash = null;
$sent  = null;   // a login just set: ['id', 'pw']
$bulk  = null;   // passwords made for everybody at once: ['done' => id => pw, 'failed' => id => why]
$open  = 0;      // the row whose form stays open after an error
$old   = [];     // what was typed, after an error

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    try {
        if (!Security::verifyCsrf()) {
            throw new RuntimeException('यो पेज धेरै बेर खुला थियो — फेरि थिच्नुहोस् · This page was open too long: press the button again.');
        }
        if ($act === 'switch') {
            if (!$isSa) {
                throw new RuntimeException('मालिक (superadmin) ले मात्र · Only the owner can switch the portals.');
            }
            $to = (string) ($_POST['to'] ?? '') === '1';
            Settings::set('portal_login_on', $to, 'bool', 'login');
            Settings::flush();
            Logger::audit('settings.portal_login', 'settings', 'portal_login_on', ['on' => !$to], ['on' => $to], 'counter portals switched ' . ($to ? 'on' : 'off'));
            $flash = ['ok', $to ? 'काउन्टर पोर्टल खुल्यो · The counter portals are open.' : 'काउन्टर पोर्टल बन्द भयो, पुरानै लगइन चल्छ · The portals are closed; the old login is back.'];
        } elseif (!$may) {
            throw new RuntimeException('लगइन मालिक (superadmin) ले मात्र बदल्न मिल्छ · Only the owner can change logins.');
        } elseif ($act === 'set') {
            $id   = (int) ($_POST['id'] ?? 0);
            $open = $id;
            $old  = ['phone' => (string) ($_POST['phone'] ?? ''), 'desk' => (string) ($_POST['desk'] ?? '')];
            $pw   = trim((string) ($_POST['password'] ?? ''));
            $done = CounterPortal::setLogin($id, ['phone' => $old['phone'], 'desk' => $old['desk'], 'password' => $pw], $me);
            $open = 0;
            $old  = [];
            if ($pw !== '') {
                $sent = ['id' => $id, 'pw' => $pw];
            } else {
                $flash = ['ok', $done === [] ? 'केही फेरिएन · Nothing changed.' : 'सेभ भयो · Saved.'];
            }
        } elseif ($act === 'fill') {
            @set_time_limit(180);
            $bulk = CounterPortal::fillPasswords($me);
            Logger::audit('admin.portal_fill', 'admin', '', null, ['made' => count($bulk['done']), 'failed' => count($bulk['failed'])], 'counter portal: passwords made for everybody without one');
            if ($bulk['done'] === [] && $bulk['failed'] === []) {
                $flash = ['ok', 'सबैको पासवर्ड पहिले नै छ · Everybody already has their own password.'];
            } elseif ($bulk['failed'] !== []) {
                $flash = ['bad', count($bulk['failed']) . ' जनाको बनेन, तल एक-एक गरी राख्नुहोस् · ' . count($bulk['failed']) . ' could not be set: do them one by one below.'];
            }
        } elseif ($act === 'new') {
            $open = -1;
            $old  = ['role' => (string) ($_POST['role'] ?? ''), 'name' => (string) ($_POST['name'] ?? ''), 'phone' => (string) ($_POST['phone'] ?? ''), 'desk' => (string) ($_POST['desk'] ?? '')];
            $pw   = trim((string) ($_POST['password'] ?? ''));
            $id   = CounterPortal::createPerson($old['role'], $old['name'], $old['phone'], $old['desk'], $pw, $me);
            $open = 0;
            $old  = [];
            $sent = ['id' => $id, 'pw' => $pw];
        }
    } catch (RuntimeException $x) {
        $flash = ['bad', $x->getMessage()];
    } catch (Throwable $x) {
        Logger::error('portal-logins failed', ['e' => $x->getMessage()]);
        $flash = ['bad', 'सेभ भएन, फेरि प्रयास गर्नुहोस् · Could not save, please try again.'];
    }
}

$on     = CounterPortal::on();
$desks  = CounterPortal::desks();
$all    = CounterDesk::all(true);
$people = Database::fetchAll(
    "SELECT a.id, a.full_name, a.username, a.phone, a.role, a.last_login_at, a.pw_is_default,
            IF(a.password_hash IS NULL OR a.password_hash = '', '', 'set') AS password_hash, UPPER(COALESCE(p.counter_code, '')) AS counter_code, COALESCE(p.country_code, '') AS country_code
       FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
      WHERE a.is_active = 1 AND a.role IN ('agent', 'counter', 'scanner')
      ORDER BY FIELD(a.role, 'counter', 'agent', 'scanner'), a.full_name, a.id"
);
$groups = array_fill_keys(array_keys($desks), []);
$rest   = [];
$ready  = 0;
foreach ($people as $p) {
    $p['need'] = CounterPortal::missing($p);
    $ready    += $p['need'] === '' ? 1 : 0;
    $slug      = $p['counter_code'] !== '' ? CounterPortal::slugFor($p['counter_code']) : '';
    if ($slug !== '') {
        $groups[$slug][] = $p;
    } else {
        $rest[] = $p;
    }
}
$notReady = count($people) - $ready;
$roleNe   = ['agent' => 'एजेन्ट · Agent', 'counter' => 'काउन्टर · Counter', 'scanner' => 'स्क्यानर · Scanner'];
$needNe   = ['' => 'तयार · Ready', 'phone' => 'मोबाइल छैन · No mobile', 'password' => 'पासवर्ड राख्नुहोस् · Set a password', 'desk' => 'काउन्टर छान्नुहोस् · Choose a counter'];
$csrf     = Security::csrfField();
$link     = static fn(string $slug): string => OpsHub::staffUrl(ltrim(CounterPortal::url($slug), '/'));

/* ---- the login just set, to copy or send -------------------------------------------- */
$cardOf = static function (int $id, string $pw) use ($link): ?array {
    $r = Database::fetch('SELECT id, full_name, username, phone, role FROM admins WHERE id = :i', ['i' => $id]);
    if ($r === null) {
        return null;
    }
    $dk   = (string) CounterDesk::forAdmin((int) $r['id'])['code'];
    $slug = $dk !== '' ? CounterPortal::slugFor($dk) : '';
    $url  = $link($slug !== '' ? $slug : ((string) $r['role'] === 'counter' && $dk === '' ? '' : CounterPortal::AGENT));
    $p10  = CounterPortal::mobile10((string) $r['phone']);
    $to   = '';
    try {
        $to = (string) preg_replace('/\D+/', '', TeamPortal::intlFor($p10, ['id' => (int) $r['id'], 'phone' => $p10]));
    } catch (Throwable $x) {
        $to = '';
    }
    $txt = Settings::getString('company_name', APP_NAME) . "\n" . $r['full_name'] . ($dk !== '' ? "\nकाउन्टर · Counter: " . CounterDesk::label($dk) : '')
         . "\nलगइन · Sign in: " . $url . "\nमोबाइल · Mobile: " . $p10 . "\nपासवर्ड · Password: " . $pw;
    return ['name' => (string) $r['full_name'], 'url' => $url, 'phone' => $p10, 'pw' => $pw, 'desk' => $dk !== '' ? CounterDesk::label($dk) : '', 'txt' => $txt,
             'wa' => 'https://wa.me/' . (strlen($to) >= 11 ? $to : '') . '?text=' . rawurlencode($txt)];   // no country we can trust = WhatsApp opens the contact picker
};
$card  = $sent !== null ? $cardOf((int) $sent['id'], (string) $sent['pw']) : null;
$cards = [];
foreach ($bulk['done'] ?? [] as $bid => $bpw) {
    if (($bc = $cardOf((int) $bid, (string) $bpw)) !== null) {
        $cards[] = $bc;
    }
}
$noPw = count(array_filter($people, static fn(array $p): bool => CounterPortal::missing($p) === 'password'));

$deskSelect = static function (string $sel, string $role) use ($all, $desks, $e): string {
    $o = '<option value="">' . ($role === 'counter' ? '— छान्नुहोस् · Choose —' : 'काउन्टर छैन · No counter') . '</option>';
    $main = array_column($desks, 'code');
    if ($sel !== '' && !isset($all[$sel])) {   // a closed counter stays chosen: saving a password must not clear it
        $o .= '<option value="' . $e($sel) . '" selected>' . $e(CounterDesk::label($sel) . ' — बन्द · closed') . '</option>';
    }
    foreach ([true, false] as $first) {
        foreach ($all as $c => $d) {
            if (in_array((string) $c, $main, true) === $first) {
                $o .= '<option value="' . $e($c) . '"' . ((string) $c === $sel ? ' selected' : '') . '>' . $e($d['name'] . ' (' . $c . ')') . '</option>';
            }
        }
    }
    return $o;
};
$row = static function (array $p) use ($e, $may, $csrf, $roleNe, $needNe, $deskSelect, $open, $old): string {
    $id  = (int) $p['id'];
    $is  = $open === $id;
    $has = CounterPortal::mobile10((string) $p['phone']);
    $own = $has !== '' && $p['country_code'] !== '' ? '+' . $p['country_code'] . ' ' . $has : (string) $p['phone'];
    $ph  = $is && isset($old['phone']) ? $old['phone'] : $own;
    $dk  = $is && isset($old['desk']) ? $old['desk'] : (string) $p['counter_code'];
    $nm  = (string) ($p['full_name'] ?: $p['username']);
    $o   = '<li class="pl-p"><details' . ($is ? ' open' : '') . '><summary><span class="pl-n"><b>' . $e($nm) . '</b><small>' . $e($roleNe[$p['role']] ?? $p['role'])
         . ($p['phone'] ? ' · ' . $e($own) : '') . '</small></span><span class="pl-s ' . ($p['need'] === '' ? 'ok' : 'no') . '">' . $e($needNe[$p['need']] ?? '') . '</span></summary>';
    if (!$may) {
        return $o . '<p class="pl-h">लगइन मालिकले मात्र बदल्न मिल्छ · Only the owner can change a login.</p></details></li>';
    }
    return $o . '<form method="post" class="pl-f" autocomplete="off">' . $csrf . '<input type="hidden" name="act" value="set"><input type="hidden" name="id" value="' . $id . '">'
         . '<label><span>मोबाइल · Mobile <small>(नेपालको: +977 सहित)</small></span><input name="phone" type="tel" inputmode="tel" maxlength="20" required value="' . $e($ph) . '"></label>'
         . '<label><span>काउन्टर · Counter</span><select name="desk"' . ($p['role'] === 'counter' ? ' required' : '') . '>' . $deskSelect($dk, (string) $p['role']) . '</select></label>'
         . '<label><span>नयाँ पासवर्ड · New password</span><span class="pl-pw"><input name="password" type="text" maxlength="72" autocomplete="new-password" autocapitalize="none" spellcheck="false" placeholder="' . ($p['need'] === 'password' ? '' : 'खाली = पुरानै · empty = keep') . '"><button type="button" data-gen>बनाइदेऊ · Make one</button></span></label>'
         . '<button class="btn pl-go" type="submit">सेभ गर्नुहोस् · Save</button></form></details></li>';
};

admin_header('काउन्टर लगइन · Counter logins', 'portal-logins.php');
?>
<style>
.pl{max-width:1080px;font-size:15px;--good:#0a6b3b;--goodbg:#e7f6ec;--bad:#a12020;--badbg:#fdecec}
:root[data-theme="dark"] .pl{--good:#7fd8a4;--goodbg:#12301f;--bad:#ff9d9d;--badbg:#3a1a1a}
.pl-h{margin:0 0 14px;color:var(--mut);line-height:1.5}
.pl-m{padding:12px 14px;border-radius:10px;font-weight:600;margin:0 0 14px}.pl-m.ok{background:var(--goodbg);color:var(--good)}.pl-m.bad{background:var(--badbg);color:var(--bad)}
.pl-sw{display:flex;gap:12px 18px;align-items:center;flex-wrap:wrap;border:1px solid var(--line);border-radius:12px;background:var(--card);padding:14px 16px;margin:0 0 16px}
.pl-sw div{flex:1 1 320px;min-width:0}.pl-sw b{font-size:17px}.pl-sw p{margin:3px 0 0;color:var(--mut);font-size:14px;line-height:1.5}
.pl-sw form{margin:0}.pl .btn{min-height:46px}
.pl-done{border:2px solid var(--good);border-radius:12px;background:var(--card);padding:16px;margin:0 0 16px}
.pl-done h2{margin:0 0 10px;font-size:18px}
.pl-done dl{display:grid;grid-template-columns:auto 1fr;gap:6px 16px;margin:0 0 14px;font-size:16px}.pl-done dt{color:var(--mut)}.pl-done dd{margin:0;font-weight:700;overflow-wrap:anywhere}
.pl-done dd.k{font:800 22px/1.3 var(--f-mono,monospace);user-select:all}
.pl-a{display:flex;gap:10px;flex-wrap:wrap}
.pl-g{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,430px),1fr));gap:16px;align-items:start}
.pl-c{border:1px solid var(--line);border-radius:12px;background:var(--card);overflow:hidden}
.pl-c>header{display:flex;align-items:center;gap:12px;padding:12px 14px;border-bottom:1px solid var(--line)}
.pl-c>header i{font:800 15px/34px var(--f-ui,sans-serif);min-width:52px;text-align:center;border-radius:6px;background:#0A1B42;color:#FFD9A8;padding:0 6px}
.pl-c>header div{flex:1;min-width:0}.pl-c>header b{display:block;font-size:16px}.pl-c>header a{font-size:14px;overflow-wrap:anywhere}
.pl-c>header button{min-height:44px;font-size:14px}
.pl-l{list-style:none;margin:0;padding:0}.pl-p{border-bottom:1px solid var(--line)}.pl-p:last-child{border-bottom:0}
.pl-p summary{display:flex;align-items:center;gap:10px;min-height:56px;padding:8px 14px;cursor:pointer;list-style:none}.pl-p summary::-webkit-details-marker{display:none}
.pl-p summary:hover{background:var(--hover)}
.pl-n{flex:1;min-width:0}.pl-n b{display:block;overflow-wrap:anywhere}.pl-n small{font-size:14px;color:var(--mut)}
.pl-s{font-size:13.5px;font-weight:700;text-align:right;max-width:46%}.pl-s.ok{color:var(--good)}.pl-s.no{color:var(--bad)}
.pl-f{display:grid;gap:12px;padding:6px 14px 16px;margin:0}
.pl-f label>span:first-child{display:block;font-size:14px;font-weight:600;margin:0 0 4px}.pl-f label small{font-size:13px;font-weight:400;color:var(--mut)}
.pl-f input,.pl-f select{width:100%;min-height:48px;padding:0 12px;font-size:16px;border:1.5px solid var(--line);border-radius:8px;background:var(--card);color:var(--ink);box-sizing:border-box}
.pl-pw{display:flex;gap:8px}.pl-pw input{flex:1;min-width:0;font-family:var(--f-mono,monospace)}.pl-pw button{min-height:48px;padding:0 12px;border-radius:8px;border:1.5px solid var(--line);background:transparent;color:var(--ink);font:600 14px/1.2 inherit;font-family:inherit;cursor:pointer}
.pl-none{padding:14px;margin:0;color:var(--bad);font-weight:600}
.pl-new{margin:0 0 16px;border:1px solid var(--line);border-radius:12px;background:var(--card)}.pl-new>summary{padding:14px 16px;font-weight:700;font-size:16px;cursor:pointer;min-height:24px}
.pl-all ul{list-style:none;margin:14px 0 0;padding:0}.pl-all li{display:flex;align-items:center;gap:10px 14px;flex-wrap:wrap;padding:10px 0;border-top:1px solid var(--line);break-inside:avoid}
.pl-all li div{flex:1 1 200px;min-width:0}.pl-all li small{display:block;font-size:14px;color:var(--mut);overflow-wrap:anywhere}.pl-all code{font:800 18px/1.3 var(--f-mono,monospace);user-select:all}.pl-all .sent{opacity:.6}
@media print{body *{visibility:hidden}#plAll,#plAll *{visibility:visible}#plAll{position:absolute;left:0;top:0;width:100%;border:0;color:#000}#plAll .btn,#plAll .pl-m{display:none}}
@media(max-width:480px){.pl-c>header{flex-wrap:wrap}.pl-c>header button{width:100%}}
@media(min-width:700px){.pl-new .pl-f{grid-template-columns:repeat(2,1fr)}.pl-new .pl-go{grid-column:1/-1;justify-self:start}}
</style>
<div class="pl">
  <p class="pl-h">हरेक काउन्टरको आफ्नै लगइन लिङ्क छ। मोबाइल नम्बर र पासवर्ड यहीँबाट राख्नुहोस् · Each counter has its own link; set the mobile and password here.</p>
  <?php if ($flash !== null): ?><p class="pl-m <?= $flash[0] === 'ok' ? 'ok' : 'bad' ?>" role="status"><?= $e($flash[1]) ?></p><?php endif; ?>

  <?php if ($card !== null): ?>
  <section class="pl-done" aria-live="polite">
    <h2>लगइन तयार भयो · Login ready — <?= $e($card['name']) ?></h2>
    <dl>
      <?php if ($card['desk'] !== ''): ?><dt>काउन्टर</dt><dd><?= $e($card['desk']) ?></dd><?php endif; ?>
      <dt>लिङ्क</dt><dd><?= $e($card['url']) ?></dd><dt>मोबाइल</dt><dd><?= $e($card['phone']) ?></dd><dt>पासवर्ड</dt><dd class="k"><?= $e($card['pw']) ?></dd>
    </dl>
    <div class="pl-a"><button type="button" class="btn" data-copy="<?= $e($card['txt']) ?>">सबै कपी गर्नुहोस् · Copy all</button><a class="btn ghost" target="_blank" rel="noopener" href="<?= $e($card['wa']) ?>">WhatsApp मा पठाउनुहोस् · Send on WhatsApp</a></div>
    <p class="pl-h" style="margin:12px 0 0">यो पासवर्ड फेरि देखिँदैन। पुरानो लगइन बन्द भयो · The password is not shown again; their old sessions are closed.</p>
  </section>
  <?php endif; ?>

  <?php if ($cards !== []): ?>
  <section class="pl-done pl-all" id="plAll" aria-live="polite">
    <h2><?= count($cards) ?> जनाको पासवर्ड बन्यो · <?= count($cards) ?> passwords made</h2>
    <p class="pl-m bad">यो सूची एकपटक मात्र देखिन्छ। पेज बन्द गर्नुअघि पठाउनुहोस् वा प्रिन्ट गर्नुहोस् · This list is shown once: send or print it before you leave.</p>
    <div class="pl-a"><button type="button" class="btn" onclick="window.print()">🖨️ सबै प्रिन्ट · Print all</button><button type="button" class="btn ghost" data-copy="<?= $e(implode("\n\n", array_column($cards, 'txt'))) ?>">सबै कपी · Copy all</button></div>
    <ul>
    <?php foreach ($cards as $c): ?>
      <li><div><b><?= $e($c['name']) ?></b><small><?= $e(($c['desk'] !== '' ? $c['desk'] . ' · ' : '') . $c['phone']) ?></small><small class="u"><?= $e($c['url']) ?></small></div><code><?= $e($c['pw']) ?></code>
        <a class="btn ghost" target="_blank" rel="noopener" data-sent href="<?= $e($c['wa']) ?>">WhatsApp</a></li>
    <?php endforeach; ?>
    </ul>
  </section>
  <?php endif; ?>

  <section class="pl-sw">
    <div><b><?= $on ? 'पोर्टल खुला छ · Portals are open' : 'पोर्टल बन्द छ · Portals are closed' ?></b>
      <p><?= $on ? 'एजेन्ट, काउन्टर र स्क्यानर मोबाइल + पासवर्डले मात्र खोल्छन्; OTP र PIN लाग्दैन · Agents, counters and scanners use mobile + password only: no OTP, no PIN.'
          : 'अहिले पुरानै लगइन (OTP / PIN) चल्दैछ। पहिले सबैको पासवर्ड राख्नुहोस्, अनि खोल्नुहोस् · The old login is in use. Set the passwords first, then open the portals.' ?>
        <?php if ($notReady > 0): ?><br><strong style="color:var(--bad)"><?= $notReady ?> जनाको लगइन अझै तयार छैन · <?= $notReady ?> of <?= count($people) ?> logins are not ready.</strong><?php endif; ?></p></div>
    <?php if ($isSa): ?><form method="post" onsubmit="return confirm(<?= $e(json_encode($on ? 'पोर्टल बन्द गर्ने? पुरानो OTP / PIN लगइन फर्किन्छ। · Close the portals? The old OTP / PIN login comes back.'
        : 'पोर्टल खोल्ने? एजेन्ट, काउन्टर र स्क्यानरलाई OTP र PIN लाग्दैन; मोबाइल + पासवर्ड थाहा पाउने जोसुकैले खोल्न सक्छ। · Open the portals? Agents, counters and scanners will need no OTP or PIN: anyone who knows the mobile and password can sign in.', JSON_UNESCAPED_UNICODE | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG)) ?>)"><?= $csrf ?><input type="hidden" name="act" value="switch"><input type="hidden" name="to" value="<?= $on ? '0' : '1' ?>"><button class="btn<?= $on ? ' ghost' : '' ?>" type="submit"><?= $on ? 'बन्द गर्नुहोस् · Close' : 'पोर्टल खोल्नुहोस् · Open the portals' ?></button></form><?php endif; ?>
  </section>

  <?php if ($may && $noPw > 0): ?>
  <section class="pl-sw">
    <div><b><?= $noPw ?> जनाको पासवर्ड बाँकी · <?= $noPw ?> need a password</b>
      <p>एक थिचाइमा सबैको छुट्टाछुट्टै पासवर्ड बन्छ, अनि WhatsApp मा पठाउनुहोस्। आफ्नै पासवर्ड भएकाको फेरिँदैन · One press makes a different password for each; those who have their own keep it.</p></div>
    <form method="post" onsubmit="if(!confirm(<?= $e(json_encode($noPw . ' जनाको नयाँ पासवर्ड बनाउने? पुरानो पासवर्ड चल्दैन र उनीहरू sign out हुन्छन्। · Make ' . $noPw . ' new passwords? The old ones stop working and these people are signed out.', JSON_UNESCAPED_UNICODE)) ?>))return false;this.querySelector('button').disabled=true;return true"><?= $csrf ?><input type="hidden" name="act" value="fill"><button class="btn" type="submit">सबैको बनाउनुहोस् · Make them all</button></form>
  </section>
  <?php endif; ?>

  <?php if ($may): ?>
  <details class="pl-new"<?= $open === -1 ? ' open' : '' ?>><summary>नयाँ मान्छे थप्नुहोस् · Add a person</summary>
    <form method="post" class="pl-f" autocomplete="off"><?= $csrf ?><input type="hidden" name="act" value="new">
      <label><span>काम · Role</span><select name="role" required><?php foreach (['counter', 'agent', 'scanner'] as $r0): ?><option value="<?= $r0 ?>"<?= ($old['role'] ?? '') === $r0 && $open === -1 ? ' selected' : '' ?>><?= $e($roleNe[$r0]) ?></option><?php endforeach; ?></select></label>
      <label><span>पूरा नाम · Full name</span><input name="name" maxlength="120" required value="<?= $e($open === -1 ? ($old['name'] ?? '') : '') ?>"></label>
      <label><span>मोबाइल · Mobile <small>(नेपालको: +977 सहित · Nepal: with +977)</small></span><input name="phone" type="tel" inputmode="tel" maxlength="20" required value="<?= $e($open === -1 ? ($old['phone'] ?? '') : '') ?>"></label>
      <label><span>काउन्टर · Counter</span><select name="desk"><?= $deskSelect($open === -1 ? (string) ($old['desk'] ?? '') : '', 'agent') ?></select></label>
      <label><span>पासवर्ड · Password</span><span class="pl-pw"><input name="password" type="text" maxlength="72" required autocomplete="new-password" autocapitalize="none" spellcheck="false" value="<?= $e(CounterPortal::makePassword()) ?>"><button type="button" data-gen>अर्को · Another</button></span></label>
      <button class="btn pl-go" type="submit">लगइन बनाउनुहोस् · Create the login</button>
    </form></details>
  <?php endif; ?>

  <div class="pl-g">
  <?php foreach ($desks as $slug => $d): ?>
    <section class="pl-c"><header><i><?= $e($d['code']) ?></i><div><b><?= $e($d['ne'] . ' · ' . $d['en']) ?></b><a href="<?= $e(CounterPortal::url($slug)) ?>?pick=1"><?= $e((string) preg_replace('#^https?://#', '', $link($slug))) ?></a></div><button type="button" class="btn ghost" data-copy="<?= $e($link($slug)) ?>">लिङ्क कपी · Copy</button></header>
      <?php if ($groups[$slug] === []): ?><p class="pl-none">यो काउन्टरमा कोही छैन · Nobody is set at this counter.</p>
      <?php else: ?><ul class="pl-l"><?php foreach ($groups[$slug] as $p) { echo $row($p); } ?></ul><?php endif; ?>
    </section>
  <?php endforeach; ?>
    <section class="pl-c"><header><i>AGT</i><div><b>काउन्टर नभएका · No counter / other town</b><a href="<?= $e(CounterPortal::url(CounterPortal::AGENT)) ?>?pick=1"><?= $e((string) preg_replace('#^https?://#', '', $link(CounterPortal::AGENT))) ?></a></div><button type="button" class="btn ghost" data-copy="<?= $e($link(CounterPortal::AGENT)) ?>">लिङ्क कपी · Copy</button></header>
      <?php if ($rest === []): ?><p class="pl-h" style="padding:14px;margin:0">सबैको काउन्टर राखिएको छ · Everybody has a counter.</p>
      <?php else: ?><ul class="pl-l"><?php foreach ($rest as $p) { echo $row($p); } ?></ul><?php endif; ?>
    </section>
  </div>
</div>
<script>
(function(){
  var L='abcdefghjkmnpqrstuvwxyz',D='23456789';
  function pick(s,n){var o='',a=new Uint32Array(1),m=Math.floor(4294967296/s.length)*s.length;while(o.length<n){crypto.getRandomValues(a);if(a[0]<m)o+=s[a[0]%s.length];}return o;}
  document.querySelectorAll('[data-gen]').forEach(function(b){b.addEventListener('click',function(){var i=b.parentNode.querySelector('input');i.value=pick(L,3)+'-'+pick(D,3)+'-'+pick(L,3);i.focus();});});
  var left=document.querySelectorAll('[data-sent]').length;
  document.querySelectorAll('[data-sent]').forEach(function(a){a.addEventListener('click',function(){if(!a.classList.contains('sent')){a.classList.add('sent');a.textContent='✓ WhatsApp';left--;}});});
  if(left)window.addEventListener('beforeunload',function(ev){if(left>0){ev.preventDefault();ev.returnValue='';}});
  document.querySelectorAll('[data-copy]').forEach(function(b){b.addEventListener('click',function(){var t=b.getAttribute('data-copy'),w=b.textContent,ok=function(){b.textContent='कपी भयो · Copied';setTimeout(function(){b.textContent=w;},1800);};
    if(navigator.clipboard&&window.isSecureContext)navigator.clipboard.writeText(t).then(ok,function(){window.prompt('Copy',t);});else window.prompt('Copy',t);});});
})();
</script>
<?php
admin_footer();
