<?php
/**
 * admin/counter-pins.php - everybody's sign-in PIN on one page (pe1, 28 Dec 2026: counters; lp1, 1 Jan 2027: agents and
 * staff too). Superadmin only. The counters go through includes/deskpin.php, a person through QuickUnlock::set.
 * Only the hash is kept: a PIN is shown once, right after it is saved, so it can be handed over.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/deskpin.php';
$admin = admin_boot('bookings.view');
if (!Auth::isSuperadmin()) { http_response_code(403); exit('Superadmin only.'); }
$e = static fn($v): string => Security::e((string) $v);

/** Everyone but the counters' own logins (they are the desks above) and the superadmin (Settings -> own PIN). */
$people = static fn(): array => Database::fetchAll(
    "SELECT a.id, a.username, a.full_name, a.phone, a.role, a.password_hash, (COALESCE(a.pin_hash, '') <> '') AS has_pin
       FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id
      WHERE a.is_active = 1 AND a.role <> 'superadmin' AND NOT (a.role = 'counter' AND COALESCE(p.counter_code, '') <> '')
      ORDER BY (a.role = 'agent') DESC, a.full_name, a.id");

$done = [];
$bad  = [];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Security::requireCsrf();
    $by = (int) $admin['id'];
    $pins = static fn(string $k): array => array_filter(array_map(static fn($v): string => is_string($v) ? trim($v) : '', is_array($_POST[$k] ?? null) ? $_POST[$k] : []), 'strlen');
    $desks = CounterDesk::all(true);
    foreach ($pins('desk') as $code => $pin) {
        $name = (string) ($desks[$code]['name'] ?? $code);
        try {
            DeskPin::set((string) $code, $pin, $by);
            $done[] = ['name' => $name, 'pin' => $pin, 'how' => 'काउन्टर → ' . $name, 'to' => preg_replace('/\D/', '', (string) ($desks[$code]['whatsapp'] ?? '')) ?? ''];
        } catch (Throwable $x) {
            $bad[] = [$name, $x instanceof RuntimeException && !($x instanceof PDOException) ? $x->getMessage() : 'सेभ भएन · Not saved'];
        }
    }
    $all = array_column($people(), null, 'id');
    foreach ($pins('who') as $id => $pin) {
        $a = $all[(int) $id] ?? null;
        if ($a === null) { continue; }
        $name = (string) ($a['full_name'] ?: $a['username']);
        try {
            if (($why = CodeLogin::newProblem('pin', $pin)) !== null) { throw new RuntimeException($why); }
            QuickUnlock::set((int) $id, 'pin', $pin);
            if ((string) $a['password_hash'] === '') {      // a PIN needs a login that has a password on file (Auth::openAfterQuick)
                Database::update('admins', ['password_hash' => Security::hashPassword(bin2hex(random_bytes(16)))], 'id = :i', ['i' => (int) $id]);
            }
            Logger::audit('staff.pin_set', 'admin', (string) $id, null, ['by' => $by], 'sign-in PIN set by the office');
            $code = (string) $a['role'] === 'agent' ? AgentWallet::agentCodeLabel((int) $id) : '';
            $done[] = ['name' => $name, 'pin' => $pin, 'how' => 'एजेन्ट → ' . ((string) $a['phone'] !== '' ? (string) $a['phone'] : ($code ?: (string) $a['username'])), 'to' => Auth::staffIntl(['id' => (int) $id, 'phone' => (string) $a['phone']])];
        } catch (Throwable $x) {
            $bad[] = [$name, $x instanceof RuntimeException && !($x instanceof PDOException) ? $x->getMessage() : 'सेभ भएन · Not saved'];
        }
    }
}

$role = ['agent' => 'एजेन्ट', 'manager' => 'म्यानेजर', 'counter' => 'काउन्टर', 'scanner' => 'स्क्यानर'];
$url  = rtrim(APP_URL, '/') . '/admin/login.php';
$row  = static function (string $field, string $key, string $name, string $sub, bool $has) use ($e): string {
    return '<label class="rw"><span><b>' . $e($name) . '</b><small>' . $e($sub) . ' · <i class="' . ($has ? 'ok">✅ PIN छ' : 'bad">PIN छैन') . '</i></small></span>'
        . '<input name="' . $field . '[' . $e($key) . ']" data-has="' . ($has ? 1 : 0) . '" inputmode="numeric" pattern="\d{4}|\d{6}" maxlength="6" autocomplete="off" placeholder="' . ($has ? '••••' : '४ अंक') . '" aria-label="' . $e($name) . ' को नयाँ PIN"></label>';
};
admin_header('सबैको PIN · Sign-in PINs', 'counter-pins');
?>
<style>.cp{max-width:820px;margin:0 auto}.cp .c{border:1px solid var(--line,#dfe5ef);border-radius:16px;background:var(--card,#fff);padding:14px 16px;margin:0 0 14px}.cp h2{margin:0 0 6px;font-size:18px}.cp .rw{display:flex;align-items:center;gap:12px;padding:9px 0;border-top:1px solid var(--line,#e6ebf3)}.cp .rw>span{flex:1;min-width:0}.cp .rw b{display:block;overflow-wrap:anywhere}.cp .rw small{font-size:13px}.cp .rw i{font-style:normal;font-weight:700}.cp input{font:700 20px system-ui;letter-spacing:.12em;text-align:center;height:48px;width:118px;flex:none;border:1.5px solid var(--line,#ccd5e3);border-radius:11px}.cp input:invalid{border-color:#B3261E}.cp .ok{color:#0B7A3B}.cp .bad{color:#B3261E}.cp .bar{position:sticky;bottom:10px;display:flex;gap:10px;flex-wrap:wrap}.cp .bar button{flex:1;min-height:52px;border:0;border-radius:13px;font:700 16px system-ui;padding:0 18px;cursor:pointer;background:#0A2A5E;color:#fff}.cp .bar .alt{background:#fff;color:#0A2A5E;border:1.5px solid #0A2A5E}@media(max-width:820px){.cp .bar{bottom:calc(76px + env(safe-area-inset-bottom));padding-right:64px}}.cp .pin{font:800 22px ui-monospace,monospace;letter-spacing:.14em}.cp .wa{display:inline-flex;align-items:center;min-height:44px;padding:0 14px;border-radius:11px;background:#128C4A;color:#fff;font-weight:700;text-decoration:none}</style>
<div class="cp">
<?php if ($bad !== []): ?><div class="c" role="alert"><h2 class="bad">सेभ भएन</h2><?php foreach ($bad as [$n, $m]): ?><div class="rw"><span><b><?= $e($n) ?></b><small class="bad"><?= $e($m) ?></small></span></div><?php endforeach; ?></div><?php endif; ?>
<?php if ($done !== []): ?><div class="c" role="status"><h2 class="ok">✅ <?= count($done) ?> जनाको PIN राखियो</h2><p>PIN यहाँ एक पटक मात्र देखिन्छ। अहिले नै पठाउनुहोस् वा लेखेर राख्नुहोस्।</p>
<?php foreach ($done as $d): $t = "S Hari Global login\n" . $url . "\n" . $d['how'] . "\nPIN: " . $d['pin'] . "\nयो PIN अरूलाई नदिनुहोस्।"; ?><div class="rw"><span><b><?= $e($d['name']) ?></b><small class="pin"><?= $e($d['pin']) ?></small></span><a class="wa" target="_blank" rel="noopener" href="https://wa.me/<?= $e(strlen($d['to']) >= 11 ? $d['to'] : '') ?>?text=<?= $e(rawurlencode($t)) ?>">💬 पठाउने</a></div><?php endforeach; ?></div><?php endif; ?>
<form method="post" autocomplete="off"><?= Security::csrfField() ?>
<div class="c"><h2>🏢 काउन्टर</h2><p>Login मा काउन्टर छानेर यही PIN ले खुल्छ। कर्मचारी फेरिँदा PIN फेर्नुहोस्।</p>
<?php foreach (CounterDesk::all(true) as $d) { $k = DeskPin::clerk((string) $d['code']); echo $row('desk', (string) $d['code'], (string) $d['name'], (string) $d['code'], $k !== null && (string) ($k['pin_hash'] ?? '') !== ''); } ?></div>
<div class="c"><h2>🤝 एजेन्ट र स्टाफ</h2><p>Login मा एजेन्ट छानेर आफ्नो मोबाइल र यही PIN ले खुल्छ।</p>
<?php foreach ($people() as $a) { echo $row('who', (string) $a['id'], (string) ($a['full_name'] ?: $a['username']), ($role[(string) $a['role']] ?? 'स्टाफ') . ' · ' . ((string) $a['phone'] !== '' ? (string) $a['phone'] : (string) $a['username']), (int) $a['has_pin'] === 1); } ?></div>
<div class="c"><h2>👑 एडमिन</h2><p>तपाईंको आफ्नै PIN: <a href="/admin/quick-unlock.php">यहाँ फेर्नुहोस्</a></p></div>
<div class="bar"><button type="button" class="alt" id="cpFill">PIN नभएकालाई आफैँ भर्ने</button><button>सबै सेभ गर्ने</button></div>
</form></div>
<script>
/* a fresh PIN for everyone without one: random, never an easy one, never the same twice; saved only on the button */
document.getElementById('cpFill').addEventListener('click', function () {
  var used = {}, all = [].slice.call(document.querySelectorAll('.cp input[data-has]'));
  all.forEach(function (i) { used[i.value] = 1; });
  all.forEach(function (i) {
    if (i.dataset.has === '1' || i.value) return; var p;
    do { var r = new Uint32Array(1); crypto.getRandomValues(r); p = String(1000 + r[0] % 9000); } while (used[p] || /^(\d)\1+$/.test(p) || '0123456789 9876543210'.indexOf(p) >= 0 || /^(19|20)\d\d$/.test(p));
    used[p] = 1; i.value = p;
  });
});
</script>
<?php admin_footer();
