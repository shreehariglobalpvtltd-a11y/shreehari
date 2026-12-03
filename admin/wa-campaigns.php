<?php
/**
 * admin/wa-campaigns.php — 💬 WhatsApp campaigns on the free outbox (sec1, 3 Dec 2026).
 *
 *   Draft -> Preview (dry run: counts only, nothing queued) -> Queue.
 *   Queue works ONLY while Settings -> wa_campaign_on is on, and puts a message
 *   in the WaSend outbox only for people whose free 24 h WhatsApp window is open
 *   now and who never said STOP (see includes/wacampaign.php). It never sends a
 *   paid template, never calls AiSensy.
 *
 *   customers.view to look; marketing.send (manager, superadmin) to save / queue.
 *   admin/campaigns.php (AiSensy / one-tap / SMS campaigns) is a separate page and
 *   is unchanged.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/wacampaign.php';
$admin = admin_boot('customers.view');
if (Auth::isCounterAgent()) {
    admin_header('WhatsApp campaigns', 'campaigns');
    echo '<div class="flash bad">Campaigns are an office page.</div>';
    admin_footer();
    exit;
}
$me      = (int) $admin['id'];
$mayAct  = Auth::isSuperadmin() || Auth::can('marketing.send');
$ready   = WaCampaign::ready();
$on      = WaCampaign::on();
$flash   = null;
$preview = null;
$e       = static fn ($v): string => Security::e((string) $v);
$id      = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);

if ($ready && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['action'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif (!$mayAct) {
        $flash = ['bad', 'Only the owner or a manager (marketing.send) can change WhatsApp campaigns.'];
    } else {
        try {
            if ($act === 'save') {
                $id = WaCampaign::save($_POST, $me, $id);
                $preview = WaCampaign::preview($id);
                $flash = ['ok', 'Saved as a draft. Dry run below - nothing was queued.'];
            } elseif ($act === 'preview') {
                $preview = WaCampaign::preview($id);
            } elseif ($act === 'queue') {
                $r = WaCampaign::queue($id, $me);
                $flash = ['ok', 'Queued ' . $r['queued'] . ' message(s) in the WhatsApp outbox (' . $r['skipped'] . ' people skipped: STOP or no free window'
                    . ($r['over_quota'] > 0 ? '; ' . $r['over_quota'] . ' left out: half of the daily outbox cap stays free for tickets and login codes' : '') . ').'];
            } elseif ($act === 'cancel') {
                $n = WaCampaign::cancel($id, $me);
                $flash = ['ok', 'Cancelled' . ($n > 0 ? ' - ' . $n . ' unsent message(s) taken out of the outbox.' : '.')];
            }
        } catch (InvalidArgumentException | RuntimeException $ex) {
            $flash = ['bad', $ex->getMessage()];
        }
    }
} elseif ($ready && $id > 0 && isset($_GET['preview'])) {
    /* sec1 fix: a GET never writes (no CSRF here) - counts are shown, not stored - and the full
       audience scan is only for the people who may queue (marketing.send). */
    try {
        if (!$mayAct) {
            throw new InvalidArgumentException('Only the owner or a manager (marketing.send) can run a dry run.');
        }
        $preview = WaCampaign::preview($id, 5, false);
    } catch (InvalidArgumentException $ex) {
        $flash = ['bad', $ex->getMessage()];
    }
}

$cur  = $ready && $id > 0 ? WaCampaign::get($id) : null;
$list = $ready ? WaCampaign::recent(30) : [];

admin_header('WhatsApp campaigns', 'campaigns');
?>
<h1>💬 WhatsApp campaigns · ह्वाट्सएप अभियान</h1>
<p class="muted">Free messages only: a person gets it only while the bot's 24 h WhatsApp window is open (they wrote to us in the last day).
STOP numbers, staff and placeholder numbers are never on the list. Paid campaigns stay on <a href="campaigns.php">Campaigns</a>.</p>
<?php if (!$on): ?>
<div class="flash bad">Switch <b>wa_campaign_on</b> is OFF (Settings → 🧩 API v2 / Sajilo): drafts and dry runs work, nothing can be queued.</div>
<?php endif; ?>
<?php if (!$ready): ?>
<div class="flash bad">Table <code>wa_campaigns</code> is missing: apply database/upgrade-2026-12-03-sec1-platform.sql.</div>
<?php endif; ?>
<?php if ($flash !== null): ?>
<div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div>
<?php endif; ?>

<?php if ($ready): ?>
<form method="post" class="card" style="padding:14px;max-width:760px">
  <?= Security::csrfField() ?>
  <input type="hidden" name="id" value="<?= (int) ($cur !== null && $cur['status'] === 'draft' ? $cur['id'] : 0) ?>">
  <label>Name<br><input name="name" maxlength="120" style="width:100%" value="<?= $e($cur['name'] ?? '') ?>"></label><br><br>
  <label>Message (Nepali; {name} {first} {link} {phone})<br>
    <textarea name="body" rows="6" maxlength="1000" style="width:100%" required><?= $e($cur['body'] ?? '') ?></textarea></label>
  <div class="muted">The STOP line is added at the end by itself.</div><br>
  <label>Link (optional, https://…)<br><input name="link_url" maxlength="500" style="width:100%" value="<?= $e($cur['link_url'] ?? '') ?>"></label><br><br>
  <label>Audience = the filter part of an <a href="customers.php">All Customers</a> link (for example <code>country=NP&amp;trips_min=2</code>; empty = everyone)<br>
    <input name="audience" maxlength="1000" style="width:100%" value="<?= $e($cur['audience'] ?? '') ?>"></label><br><br>
  <?php if ($mayAct): ?><button name="action" value="save" class="btn">Save draft + dry run</button><?php endif; ?>
</form>
<?php endif; ?>

<?php if ($preview !== null && $cur !== null): ?>
<div class="card" style="padding:14px;max-width:760px;margin-top:12px">
  <h3>Dry run · <?= $e($cur['name']) ?> (#<?= (int) $cur['id'] ?>)</h3>
  <table class="table">
    <tr><td>On the list</td><td><b><?= (int) $preview['total'] ?></b></td></tr>
    <tr><td>Said STOP</td><td><?= (int) $preview['optout'] ?></td></tr>
    <tr><td>Free window open now</td><td><?= (int) $preview['window_open'] ?></td></tr>
    <tr><td>Held by the WhatsApp saver (paid needed)</td><td><?= (int) $preview['held_saver'] ?></td></tr>
    <tr><td>No free window (paid needed)</td><td><?= (int) $preview['no_window'] ?></td></tr>
    <tr><td>Campaign room left today (half of the outbox daily cap)</td><td><?= (int) $preview['quota'] ?><?= (int) $preview['over_quota'] > 0 ? ' · ' . (int) $preview['over_quota'] . ' left out' : '' ?></td></tr>
    <tr><td><b>Would be queued now</b></td><td><b><?= (int) $preview['would_queue'] ?></b></td></tr>
  </table>
  <?php if ($preview['ceiling'] !== ''): ?><div class="flash bad"><?= $e($preview['ceiling']) ?></div><?php endif; ?>
  <?php foreach ($preview['sample'] as $s): ?>
    <div class="muted" style="margin-top:8px"><?= $e($s['to']) ?></div>
    <pre style="white-space:pre-wrap;background:#f6f6f6;padding:8px;border-radius:6px"><?= $e($s['text']) ?></pre>
  <?php endforeach; ?>
  <?php if ($mayAct && $cur['status'] === 'draft'): ?>
  <form method="post" style="display:inline">
    <?= Security::csrfField() ?><input type="hidden" name="id" value="<?= (int) $cur['id'] ?>">
    <button name="action" value="queue" class="btn" <?= $on ? '' : 'disabled' ?>
      onclick="return confirm('Queue <?= (int) $preview['would_queue'] ?> WhatsApp message(s)?')">Queue <?= (int) $preview['would_queue'] ?> now</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<?php if ($list !== []): ?>
<h3 style="margin-top:18px">Recent</h3>
<table class="table">
  <tr><th>#</th><th>Name</th><th>Status</th><th>Queued</th><th>Updated</th><th></th></tr>
  <?php foreach ($list as $c): ?>
  <tr>
    <td><?= (int) $c['id'] ?></td><td><?= $e($c['name']) ?></td><td><?= $e($c['status']) ?></td>
    <td><?= (int) $c['queued_n'] ?></td><td><?= $e($c['updated_at']) ?></td>
    <td>
      <?php if ($mayAct): ?><a href="?id=<?= (int) $c['id'] ?>&amp;preview=1">Dry run</a><?php endif; ?>
      <?php if ($mayAct && $c['status'] !== 'cancelled'): ?>
      <form method="post" style="display:inline">
        <?= Security::csrfField() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
        <button name="action" value="cancel" class="btn-link" onclick="return confirm('Cancel this campaign?')">Cancel</button>
      </form>
      <?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
</table>
<?php endif; ?>
<?php admin_footer(); ?>
