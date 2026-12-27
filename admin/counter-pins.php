<?php
/** admin/counter-pins.php - each counter's PIN for the ticket POS (pe1, 28 Dec 2026). Superadmin only; includes/deskpin.php. */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/deskpin.php';
$admin = admin_boot('bookings.view');
if (!Auth::isSuperadmin()) { http_response_code(403); exit('Superadmin only.'); }
$e = static fn($v): string => Security::e((string) $v);
$msg = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Security::requireCsrf();
    try {
        $p = (string) ($_POST['pin'] ?? '');
        if ($p !== (string) ($_POST['pin2'] ?? '')) { throw new RuntimeException('दुई पटकको PIN मिलेन · The two PINs are not the same.'); }
        $r = DeskPin::set((string) ($_POST['code'] ?? ''), $p, (int) $admin['id']);
        $msg = ['ok', '✅ PIN राखियो · Saved' . ($r['created'] ? ' — यो काउन्टरको नयाँ login बन्यो (' . $r['username'] . ')' : '')];
    } catch (RuntimeException $x) {
        $msg = ['bad', $x instanceof PDOException ? 'सेभ भएन · Not saved' : $x->getMessage()];
    }
}
admin_header('काउन्टरको PIN · Counter PINs', 'counters');
?>
<style>.cp{max-width:820px;margin:0 auto}.cp .c{border:1px solid var(--line,#dfe5ef);border-radius:16px;background:var(--card,#fff);padding:14px 16px;margin:0 0 12px}.cp form{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.cp label{display:grid;gap:3px;font-size:13px;font-weight:700}.cp input{font:700 18px system-ui;min-height:46px;width:130px;border:1.5px solid var(--line,#ccd5e3);border-radius:11px;padding:0 12px}.cp button{min-height:46px;border:0;border-radius:11px;background:#0A2A5E;color:#fff;font-weight:700;padding:0 20px}.cp h3{margin:0 0 8px}.cp .ok{color:#0B7A3B}.cp .bad{color:#B3261E}</style>
<div class="cp"><?php if ($msg !== null): ?><div class="c <?= $e($msg[0]) ?>" role="status"><b><?= $e($msg[1]) ?></b></div><?php endif; ?>
<p>काउन्टरले S Hari Global Private Limited मा आफ्नो ठाउँ छानेर यही PIN ले खोल्छ। 4 वा 6 अंक राख्नुहोस्, 1234 जस्तो सजिलो नराख्नुहोस्। कर्मचारी फेरिँदा PIN फेर्नुहोस्।</p>
<?php foreach (CounterDesk::all(true) as $d): $k = DeskPin::clerk((string) $d['code']); $has = $k !== null && (string) ($k['pin_hash'] ?? '') !== ''; ?>
<div class="c"><h3>📍 <?= $e($d['name']) ?> <small class="<?= $has ? 'ok' : 'bad' ?>"><?= $has ? '✅ PIN छ' : ($k === null ? 'login छैन, PIN राख्दा आफैँ बन्छ' : 'PIN छैन') ?></small></h3>
<form method="post" autocomplete="off"><?= Security::csrfField() ?><input type="hidden" name="code" value="<?= $e($d['code']) ?>"><label>नयाँ PIN<input name="pin" type="password" inputmode="numeric" pattern="\d{4}|\d{6}" maxlength="6" required autocomplete="new-password"></label><label>फेरि PIN<input name="pin2" type="password" inputmode="numeric" pattern="\d{4}|\d{6}" maxlength="6" required autocomplete="new-password"></label><button><?= $has ? 'PIN फेर्ने' : 'PIN राख्ने' ?></button></form></div>
<?php endforeach; ?></div>
<?php admin_footer();
