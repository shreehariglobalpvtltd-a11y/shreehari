<?php
/**
 * admin/friend-refs.php — 🤝 refer-a-friend book (wc1 MK3, 2 Dec 2026).
 *
 * Who brought whom. Opening the page runs FriendRef::evaluate(), which
 * moves a claim from "pending" to "due" once the friend's first confirmed,
 * unrefunded trip has travelled (no cron needed). A person then decides:
 *   ✖ reject (with a reason), or
 *   ✅ "मैले हातैले दिएँ" — the reward was given BY HAND; this only records
 *      who, when and a note. The app never pays, never writes a wallet,
 *      commission, loyalty point or coupon (owner rule).
 *
 * Deciding: coupons.edit (manager) or super-admin. Switch, reward sentence
 * and monthly cap: super-admin only.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/friendref.php';

$admin = admin_boot('payments.view');
if (Auth::isCounterAgent()) {
    admin_header('Refer a friend', 'friend-refs');
    echo '<div class="flash bad">This is an office page.</div>';
    admin_footer();
    exit;
}
$canDecide = Auth::isSuperadmin() || Auth::can('coupons.edit');
$isOwner   = Auth::isSuperadmin();
$e         = static fn ($v): string => Security::e((string) $v);
$flash     = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif ($do === 'settings') {
        if (!$isOwner) {
            $flash = ['bad', 'Only the owner (super-admin) can change these.'];
        } else {
            $on   = isset($_POST['friend_ref_on']);
            $text = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST['friend_ref_reward_text'] ?? '')) ?? ''), 0, 200);
            $cap  = max(0, min(100, (int) ($_POST['friend_ref_max_month'] ?? 10)));
            $before = ['on' => FriendRef::on(), 'text' => Settings::getString('friend_ref_reward_text', ''), 'cap' => Settings::getInt('friend_ref_max_month', 10)];
            Settings::set('friend_ref_on', $on, 'bool', 'marketing', true);
            Settings::set('friend_ref_reward_text', $text, 'string', 'marketing', false);
            Settings::set('friend_ref_max_month', $cap, 'int', 'marketing', false);
            Settings::flush();
            Logger::audit('friend_ref.settings', 'settings', 'wc1', $before, ['on' => $on, 'text' => $text, 'cap' => $cap], 'by admin #' . (int) $admin['id']);
            $flash = ['ok', 'Saved.'];
        }
    } elseif (!$canDecide) {
        $flash = ['bad', 'Only a manager (coupons.edit) can decide.'];
    } elseif ($do === 'reject' || $do === 'paid') {
        $ok = FriendRef::decide((int) ($_POST['id'] ?? 0), $do, (int) $admin['id'], (string) ($_POST['note'] ?? ''));
        $flash = $ok
            ? ['ok', $do === 'paid' ? 'दर्ता भयो: हातैले दिइयो · Recorded as given by hand.' : 'अस्वीकार गरियो · Rejected.']
            : ['bad', 'यो अवस्थामा मिल्दैन · Not possible in this state.'];
    }
}

$moved = 0;
try {
    $moved = FriendRef::evaluate();
} catch (Throwable $ex) {
    $flash = $flash ?? ['bad', 'Tables missing? Run database/upgrade-2026-12-02-promo-friendref.sql'];
}
$state = (string) ($_GET['s'] ?? '');
$rows  = [];
try {
    $rows = FriendRef::claims($state);
} catch (Throwable $ignored) {
}
$label = ['pending' => '⏳ पर्खँदै · pending', 'due' => '🟢 दिनुपर्ने · due', 'rejected' => '✖ अस्वीकार · rejected', 'paid_by_hand' => '✅ हातैले दिइयो · paid by hand'];

admin_header('🤝 Refer a friend', 'friend-refs');
?>
<style>
.fr-sec{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin:0 0 16px;min-width:0}
.fr-sec h3{margin:0 0 8px;font-size:15px}
.fr-rule{font-size:12.5px;padding:8px 10px;border-radius:10px;background:var(--ok-bg,#ecfdf5);margin:6px 0}
.fr-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 10px}.fr-tabs a{min-height:40px;display:inline-flex;align-items:center}
.fr-tbl{width:100%;border-collapse:collapse;font-size:13px}
.fr-tbl td,.fr-tbl th{border-top:1px solid var(--line);padding:7px 4px;text-align:left;vertical-align:top;overflow-wrap:anywhere}
.fr-act{display:flex;flex-wrap:wrap;gap:6px;align-items:center}
.fr-act input[type=text]{min-height:40px;min-width:0;flex:1 1 140px}
.fr-set label{display:block;font-size:13px;margin:0 0 10px}
.fr-set input[type=text],.fr-set input[type=number]{width:100%;min-height:44px;margin-top:4px}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>
<?php if ($moved > 0): ?><div class="flash ok"><?= (int) $moved ?> नयाँ "दिनुपर्ने" · new due (first trip travelled)</div><?php endif; ?>

<div class="fr-sec">
  <h3>🛡 नियम · Rules</h3>
  <div class="fr-rule">💵 एपले कहिल्यै पैसा दिँदैन वा "paid" गर्दैन। इनाम तपाईंले हातैले दिनुहुन्छ, यहाँ कसले, कहिले, के दिएको मात्र लेखिन्छ।</div>
  <div class="fr-rule">🧾 "दिनुपर्ने" = साथीको पहिलो टिकट पक्का, यात्रा सकियो, रद्द / रिफन्ड छैन। आफ्नै नम्बर, पुराना यात्री र महिनाको सीमा माथिका दाबी दर्ता हुँदैनन्।</div>
  <div class="fr-rule">🔗 यो एजेन्टको ?ref= कोड होइन — एजेन्ट कमिसन जस्ताको तस्तै रहन्छ।</div>
</div>

<form method="post" class="fr-sec fr-set">
  <?= Security::csrfField() ?><input type="hidden" name="do" value="settings">
  <h3>🎛 Settings <?= $isOwner ? '' : '<small style="font-weight:400;color:var(--mut)">(view only)</small>' ?></h3>
  <label><input type="checkbox" name="friend_ref_on" value="1" <?= FriendRef::on() ? 'checked' : '' ?> <?= $isOwner ? '' : 'disabled' ?>> <b>साथीलाई बोलाउने कार्ड एपमा</b> <code>friend_ref_on</code></label>
  <label>इनामको वाक्य (तपाईंकै शब्द, जस्ताको तस्तै देखिन्छ; खाली = कुनै वाचा छैन) · Reward sentence
    <input type="text" name="friend_ref_reward_text" maxlength="200" value="<?= $e(Settings::getString('friend_ref_reward_text', '')) ?>" <?= $isOwner ? '' : 'disabled' ?>></label>
  <label>एक कोडले महिनामा बढीमा · Max friends per code per month
    <input type="number" name="friend_ref_max_month" min="0" max="100" value="<?= (int) Settings::getInt('friend_ref_max_month', 10) ?>" <?= $isOwner ? '' : 'disabled' ?>></label>
  <?php if ($isOwner): ?><button class="btn" type="submit">💾 Save</button><?php endif; ?>
</form>

<div class="fr-sec">
  <h3>📋 दाबीहरू · Claims</h3>
  <div class="fr-tabs">
    <a class="btn <?= $state === '' ? '' : 'ghost' ?>" href="?">सबै · all</a>
    <?php foreach ($label as $k => $l): ?><a class="btn <?= $state === $k ? '' : 'ghost' ?>" href="?s=<?= $e($k) ?>"><?= $e($l) ?></a><?php endforeach; ?>
  </div>
  <table class="fr-tbl">
    <tr><th>बोलाउने · Referrer</th><th>साथी · Friend</th><th>अवस्था · State</th><th></th></tr>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td><?= $e($r['owner_phone10'] ?? '—') ?><br><small><code><?= $e($r['code']) ?></code></small></td>
        <td><?= $e($r['friend_phone10']) ?><br><small><?= $e(substr((string) $r['claimed_at'], 0, 16)) ?><?= $r['pnr'] ? ' · ' . $e($r['pnr']) : '' ?></small></td>
        <td><?= $e($label[$r['state']] ?? $r['state']) ?>
          <?= $r['reason'] !== '' ? '<br><small>' . $e($r['reason']) . '</small>' : '' ?>
          <?= $r['paid_note'] !== '' ? '<br><small>📝 ' . $e($r['paid_note']) . '</small>' : '' ?>
          <?= $r['decided_at'] ? '<br><small>' . $e(substr((string) $r['decided_at'], 0, 16)) . ' · #' . (int) $r['decided_by'] . '</small>' : '' ?></td>
        <td>
          <?php if ($canDecide && in_array($r['state'], ['pending', 'due'], true)): ?>
            <form method="post" class="fr-act"><?= Security::csrfField() ?><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
              <input type="text" name="note" maxlength="200" placeholder="टिप्पणी · note">
              <?php if ($r['state'] === 'due'): ?><button class="btn" type="submit" name="do" value="paid">✅ मैले हातैले दिएँ</button><?php endif; ?>
              <button class="btn ghost" type="submit" name="do" value="reject">✖ अस्वीकार</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if ($rows === []): ?><tr><td colspan="4" style="color:var(--mut)">— अहिलेसम्म कुनै छैन · none yet</td></tr><?php endif; ?>
  </table>
</div>
<?php admin_footer(); ?>
