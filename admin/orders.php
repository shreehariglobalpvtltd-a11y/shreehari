<?php
/**
 * =====================================================================
 *  admin/orders.php — अर्डर · Module orders (3 Dec 2026, mod1).
 *
 *  Office (bookings.edit): the orders of the service modules (parcel pilot
 *  today), newest first, filter by module / status / order no / phone;
 *  move an order along (ModuleOrders::TRANSITIONS) with a note and a place
 *  for the tracking trail. "Paid" needs payments.verify and a transaction
 *  number (the customer's proof or one typed here); "Cancelled" only a
 *  super-admin or a manager, and moves no money (the owner settles it by
 *  hand). Every change is audited (order.status) - the same service the
 *  API uses. Read-only while modules_on is OFF.
 * =====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/servicemodules.php';

$admin = admin_boot('bookings.edit');
$role  = (string) ($admin['role'] ?? '');
$e     = static fn($v): string => Security::e((string) $v);
$ready = ServiceModules::ready();
$on    = ServiceModules::engineOn();
$canVerify = $role === 'superadmin' || Auth::can('payments.verify');
$canCancel = in_array($role, ModuleOrders::CANCEL_ROLES, true);
$flash = [];

$fMod = preg_match('/^[a-z]{2,20}$/', (string) ($_GET['module'] ?? '')) === 1 ? (string) $_GET['module'] : '';
$fSt  = isset(ModuleOrders::STATUSES[(string) ($_GET['status'] ?? '')]) ? (string) $_GET['status'] : '';
$fQ   = Security::clean((string) ($_GET['q'] ?? ''), 40);
$after = ctype_digit((string) ($_GET['after'] ?? '')) ? (int) $_GET['after'] : null;
$qs = static fn(array $x = []): string => 'orders.php?' . http_build_query(array_filter(
    ['module' => $fMod, 'status' => $fSt, 'q' => $fQ] + $x, static fn($v): bool => $v !== null && $v !== ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash[] = ['bad', 'Session expired — फेरि खोल्नुहोस् · please reload.'];
    } elseif (!$ready || !$on) {
        $flash[] = ['bad', 'मोड्युल बन्द छ (modules_on = 0) · The module engine is switched off.'];
    } elseif ((string) ($_POST['act'] ?? '') === 'status') {
        try {
            $o = ModuleOrders::setStatus((int) ($_POST['id'] ?? 0), (string) ($_POST['to'] ?? ''),
                ['id' => (int) $admin['id'], 'role' => $role, 'can_verify' => $canVerify],
                ['note' => (string) ($_POST['note'] ?? ''), 'place' => (string) ($_POST['place'] ?? ''),
                 'payment_ref' => (string) ($_POST['payment_ref'] ?? '')]);
            $st = (string) $o['status'];
            $flash[] = ['ok', $o['order_no'] . ' → ' . ModuleOrders::STATUSES[$st][0] . ' · ' . ModuleOrders::STATUSES[$st][1]];
        } catch (ModuleError $ex) {
            $flash[] = ['bad', $ex->getMessage()];
        } catch (Throwable $ex) {
            Logger::exception($ex, 'admin');
            $flash[] = ['bad', 'त्रुटि · Error: ' . $ex->getMessage()];
        }
    }
}

$limit = 50;
$rows = $ready && $on ? ModuleOrders::listFor(['module' => $fMod, 'status' => $fSt, 'q' => $fQ], $limit, $after) : [];
$more = count($rows) > $limit;
$rows = array_slice($rows, 0, $limit);
$mods = $ready ? ServiceModules::all() : [];

admin_header('अर्डर · Orders', 'orders');
?>
<style>
.od-grid{display:grid;gap:14px;max-width:960px}
.od-card{background:var(--surface,#fff);border:1px solid var(--line);border-radius:14px;padding:14px 16px}
.od-card h2{margin:0 0 6px;font-size:16px}.od-card p.hint,.od-grid p.hint{margin:0 0 10px;color:var(--muted);font-size:12.5px}
.od-flash{padding:9px 12px;border-radius:10px}.od-flash.ok{background:#e9f8ee;color:#0a7c2f}.od-flash.bad{background:#fdecec;color:#b3261e}
.od-f{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.od-f label{font-size:12px;color:var(--muted)}.od-f input,.od-f select{display:block;width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid var(--line);border-radius:9px;min-height:44px;font:inherit}
.od-item{border:1px solid var(--line);border-radius:12px;padding:10px 12px;margin:0 0 10px}
.od-item.st-cancelled{opacity:.6}.od-item.st-delivered{border-color:#9bd3ad;background:#f3fbf5}
.od-top{display:flex;flex-wrap:wrap;justify-content:space-between;gap:6px;align-items:baseline}
.od-pill{display:inline-block;border-radius:999px;padding:2px 9px;font-size:12px;font-weight:700;background:#eef2ff;color:#3730a3}
.od-pill.awaiting_payment,.od-pill.cancel_requested{background:#fff4e5;color:#9a5b00}.od-pill.paid,.od-pill.delivered{background:#e9f8ee;color:#0a7c2f}
.od-ppl{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:4px 12px;margin:6px 0;font-size:13.5px}
.od-ppl a{font-weight:700;white-space:nowrap}
.od-act{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:6px;margin-top:8px}
.od-act input,.od-act select{box-sizing:border-box;width:100%;padding:6px 8px;border:1px solid var(--line);border-radius:8px;min-height:40px;font:inherit}
.od-act .btn{min-height:40px}
.od-ev{font-size:12.5px;margin:6px 0 0;padding-left:18px}
</style>
<div class="od-grid">
  <?php foreach ($flash as [$t, $m]): ?><div class="od-flash <?= $e($t) ?>"><?= $e($m) ?></div><?php endforeach; ?>
  <?php if (!$ready): ?>
    <div class="od-flash bad">तालिका अझै बनेको छैन · Run database/upgrade-2026-12-03-mod1-modules-orders.sql first.</div>
  <?php elseif (!$on): ?>
    <div class="od-flash bad">मोड्युल बन्द छ (modules_on = 0) · The module engine is switched off in Easy settings.</div>
  <?php endif; ?>

  <form method="get" class="od-card">
    <h2>📋 अर्डर · Orders</h2>
    <div class="od-f">
      <label>मोड्युल · Module<select name="module"><option value="">सबै · All</option>
        <?php foreach ($mods as $m): if ((string) $m['code'] === 'bus') { continue; } ?><option value="<?= $e($m['code']) ?>" <?= $fMod === $m['code'] ? 'selected' : '' ?>><?= $e($m['name_ne'] . ' · ' . $m['name']) ?></option><?php endforeach; ?>
      </select></label>
      <label>अवस्था · Status<select name="status"><option value="">सबै · All</option>
        <?php foreach (ModuleOrders::STATUSES as $k => [$ne, $en]): ?><option value="<?= $e($k) ?>" <?= $fSt === $k ? 'selected' : '' ?>><?= $e($ne . ' · ' . $en) ?></option><?php endforeach; ?>
      </select></label>
      <label>खोज · Search<input name="q" value="<?= $e($fQ) ?>" placeholder="PC-… / 98…"></label>
      <label>&nbsp;<button class="btn" type="submit" style="width:100%;min-height:44px">हेर्नुहोस् · Show</button></label>
    </div>
  </form>

  <div class="od-card">
    <h2>सूची · List (<?= count($rows) ?>)</h2>
    <p class="hint">"भुक्तानी भयो" = पैसा आफैं जाँचेर मात्र। रद्द = सुपर-एडमिन / म्यानेजर, पैसा फिर्ता हातैले · "Paid" only after you checked the money yourself. Cancel = super-admin / manager; any refund is settled by hand.</p>
    <?php if ($rows === []): ?><p class="hint">अर्डर छैन · No orders.</p><?php endif; ?>
    <?php foreach ($rows as $o): $v = ModuleOrders::staffView($o, true); $st = $v['status']; $d = $v['details']; ?>
      <div class="od-item st-<?= $e($st) ?>">
        <div class="od-top">
          <b><?= $e($v['order_no']) ?> · <?= $e($v['from_place']) ?> → <?= $e($v['to_place']) ?></b>
          <span><span class="od-pill <?= $e($st) ?>"><?= $e($v['status_ne'] . ' · ' . $v['status_en']) ?></span>
            <span class="od-pill"><?= $e(($v['currency'] === 'NPR' ? 'रू ' : '₹ ') . number_format((float) $v['amount'])) ?> · <?= $e($v['payment_method'] === 'fonepay_qr' ? 'Fonepay QR' : 'UPI') ?></span></span>
        </div>
        <div class="od-ppl">
          <span>पठाउने · Sender: <?= $e($v['sender']['name']) ?> <a href="tel:<?= $e($v['sender']['phone']) ?>">📞 <?= $e($v['sender']['phone']) ?></a></span>
          <span>बुझ्ने · Receiver: <?= $e($d['receiver']['name'] ?? '') ?> <a href="tel:<?= $e($d['receiver']['phone'] ?? '') ?>">📞 <?= $e($d['receiver']['phone'] ?? '') ?></a> <?= $e($d['receiver']['address'] ?? '') ?></span>
          <span>सामान · Items: <?= $e($d['contents'] ?? '') ?> · <?= (int) ($d['pieces'] ?? 1) ?> pcs · <?= $e($d['weight_kg'] ?? '') ?> kg (<?= $e($d['chargeable_kg'] ?? '') ?> kg charged)</span>
          <span>कारोबार नम्बर · Txn: <b><?= $e($v['payment_ref'] !== '' ? $v['payment_ref'] : '—') ?></b> · <?= $e(date('d M H:i', strtotime($v['created_at']) ?: time())) ?></span>
        </div>
        <details><summary class="hint">ट्र्याकिङ · Tracking (<?= count($v['events']) ?>)</summary>
          <ol class="od-ev"><?php foreach ($v['events'] as $ev): ?>
            <li><?= $e($ev['at']) ?> · <b><?= $e($ev['status_ne']) ?></b><?= $ev['place'] !== '' ? ' · 📍 ' . $e($ev['place']) : '' ?><?= $ev['note'] !== '' ? ' · ' . $e($ev['note']) : '' ?> <span class="hint"><?= $e($ev['by'] ?? '') ?></span></li>
          <?php endforeach; ?></ol>
        </details>
        <?php
        $next = array_values(array_filter($v['next'], static fn(string $t): bool => ($t !== 'cancelled' || $canCancel) && ($t !== 'paid' || $canVerify)));
        if ($next !== [] && $on && $ready): ?>
          <form method="post" action="<?= $e($qs()) ?>" class="od-act">
            <?= Security::csrfField() ?><input type="hidden" name="act" value="status"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
            <select name="to" required><?php foreach ($next as $t): ?><option value="<?= $e($t) ?>"><?= $e(ModuleOrders::STATUSES[$t][0] . ' · ' . ModuleOrders::STATUSES[$t][1]) ?></option><?php endforeach; ?></select>
            <input name="place" maxlength="120" placeholder="ठाउँ · Place">
            <input name="note" maxlength="200" placeholder="नोट / कारण · Note / reason">
            <?php if (in_array('paid', $next, true)): ?><input name="payment_ref" maxlength="40" placeholder="UTR / Txn (paid)" value=""><?php endif; ?>
            <button class="btn btn-orange" type="submit">✔ बदल्नुहोस् · Update</button>
          </form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($more && $rows !== []): $last = end($rows); ?>
      <p><a class="btn ghost" href="<?= $e($qs(['after' => (int) $last['id']])) ?>">पुराना · Older →</a></p>
    <?php endif; ?>
  </div>
  <p class="hint"><a href="modules.php">🧩 मोड्युल · Modules →</a></p>
</div>
<?php admin_footer(); ?>
