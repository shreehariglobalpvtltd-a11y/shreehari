<?php
/**
 * admin/wa-pending.php — tickets WhatsApp did not deliver (20 Sep 2026).
 *
 * Meta refuses every business-initiated message while the WhatsApp Business
 * Account has no payment method (error 131042), so a passenger who has never
 * written to us cannot be reached by the API at all. That is a billing wall,
 * not a bug, and it can last days.
 *
 * Meanwhile the tickets still have to arrive. This page is the desk's list of
 * exactly who is waiting, each with a one-tap WhatsApp link that opens the
 * chat on the staff phone with the whole ticket message already typed — a
 * person pressing send, which Meta never blocks. "Handed over" writes the
 * same message_logs row the automatic send would have, so the passenger drops
 * off this list and the retry cron stops chasing them.
 *
 * The moment billing works, this page empties itself: the cron drains the
 * backlog and nothing new lands here.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');

require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/ticketactions.php';

$canSend = Auth::isSuperadmin() || Auth::isCounterAgent() || Auth::can('bookings.edit') || Auth::can('payments.verify');
/* 15 Oct 2026 (2G-retry-share): "Resend" posts to booking-view.php's own
   resend_wa - the same handler, gate (payments.verify) and send path as the
   button on the booking page; nothing new sends from here. */
$canResend = Auth::isSuperadmin() || Auth::can('payments.verify');
$flash   = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif (!$canSend) {
        $flash = ['bad', 'You may not mark tickets as handed over.'];
    } else {
        $bid = (int) ($_POST['booking_id'] ?? 0);
        $b   = $bid > 0 ? Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $bid]) : null;
        if ($b === null) {
            $flash = ['bad', 'That booking no longer exists.'];
        } elseif (!TicketActions::mayHandle($b)) {   // tix1: the list is scoped, so the button must be too
            $flash = ['bad', 'यो टिकट तपाईंको होइन · This ticket belongs to another desk or agent.'];
        } else {
            /* The same row the automatic send writes, so every screen that
               reads delivery state agrees — and the retry cron lets go. */
            Notify::logOutbound(
                (string) $b['contact_phone'],
                'Ticket ' . (string) $b['pnr'] . ' handed over on WhatsApp by the desk.',
                'sent',
                ['provider' => 'manual', 'bookingId' => (int) $b['id'], 'purpose' => 'ticket']
            );
            Logger::audit('wa.handover', 'booking', (string) $b['pnr'], null,
                ['to' => (string) $b['contact_phone']], 'ticket sent by hand from wa-pending');
            $flash = ['ok', 'Marked — ' . (string) $b['pnr'] . ' is off the list.'];
        }
    }
}

/* Confirmed, still travelling, and the newest WhatsApp attempt failed —
   the same shape cron/whatsapp-retry.php uses to decide who is owed. */
/* A counter agent sees only the tickets they sold (bookings.view reaches
   this page, and the register rule is "an agent never reads another
   agent's book"); the office sees everyone's. b.* rides along so the
   WhatsApp number can be built per row without a second SELECT. */
$scopeId  = Auth::bookingScopeAdminId();
$scopeSql = $scopeId !== null ? ' AND b.sold_by_admin_id = :scope' : '';
$deskCode = Auth::deskScopeCode();   // tix1: an isolated counter sees its own desk, as on Find ticket
if ($deskCode !== null && CounterDesk::stampColumn()) { $scopeSql .= ' AND ' . CounterDesk::scopeClause('b', 'desk'); }
/* qa1 (30 Nov 2026): the "hi" queue's own delivered ticket (AiSensy / the free window) counts too */
$queueSql = (int) Database::scalar(
    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'wa_ticket_queue'", [], 0
) > 0 ? " AND NOT EXISTS (SELECT 1 FROM wa_ticket_queue q WHERE q.booking_id = b.id AND q.role IN ('customer','alt')
                                 AND q.status IN ('sent','delivered','read'))" : '';
$rows = Database::fetchAll(
    "SELECT b.*,
            m.error AS last_error, m.created_at AS last_try,
            (SELECT MIN(bl.travel_date) FROM booking_legs bl WHERE bl.booking_id = b.id) AS travel_date,
            (SELECT COUNT(*) FROM message_logs t WHERE t.booking_id = b.id AND t.channel = 'whatsapp') AS tries
       FROM bookings b
       JOIN message_logs m
         ON m.id = (SELECT m2.id FROM message_logs m2
                     WHERE m2.booking_id = b.id AND m2.channel = 'whatsapp'
                       AND (m2.purpose IS NULL OR m2.purpose IN ('ticket','ticket_update','ticket_resend','ticket_rescue','aisensy_ticket'))
                     ORDER BY m2.id DESC LIMIT 1)
      WHERE b.status = 'confirmed'
        AND m.status IN ('failed', 'skipped')   -- tix1: a send held back to save money (Nepal, free-window only) reached nobody either
        -- qa1 (30 Nov 2026): the newest TICKET row decides (an office / agent copy that failed after
        -- the ticket is not the passenger's ticket), and a ticket AiSensy / the hi-queue delivered
        -- is not pending - the retry cron's own rule (alreadyHasTicket)
        AND NOT EXISTS (SELECT 1 FROM message_logs a
                         WHERE a.booking_id = b.id AND a.provider = 'aisensy'
                           AND (a.purpose IS NULL OR a.purpose <> 'seller_copy')
                           AND a.status IN ('sent','delivered','read'))"
    . $queueSql . "
        AND EXISTS (SELECT 1 FROM booking_legs bl WHERE bl.booking_id = b.id AND bl.travel_date >= CURDATE())"
    . $scopeSql . "
      ORDER BY travel_date ASC, b.id DESC
      LIMIT 200",
    ($scopeId !== null ? ['scope' => $scopeId] : []) + (str_contains($scopeSql, ':desk') ? ['desk' => $deskCode] : [])
);

/** tix1: the desk sends the same words as every other ticket button (date, pickup, seats, balance, short link). */
$linksFor = static fn(array $r): ?array => TicketActions::links($r);

$blocked = 0;
foreach ($rows as $r) {
    if (str_contains((string) $r['last_error'], '131042')) {
        $blocked++;
    }
}

admin_header('Tickets to hand over', 'wa-pending');
?>
<style>
  .wp-note{background:#fff8e6;color:#3a2c00;border:1px solid #f0d89a;border-radius:10px;padding:12px 14px;margin-bottom:16px;font-size:13px;line-height:1.6}
  .wp-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:18px}
  .wp-card{background:#fff;color:#0f1b33;border:1px solid #e5e9f0;border-radius:12px;padding:14px}
  .wp-card .hv{font-size:22px;font-weight:700}
  .wp-msg{font-size:11px;color:#66708a;white-space:pre-wrap;max-height:60px;overflow:hidden}
</style>

<?php if ($flash !== null): ?>
  <div class="flash <?= Security::e($flash[0]) ?>"><?= Security::e($flash[1]) ?></div>
<?php endif; ?>

<div class="wp-grid">
  <div class="wp-card"><div class="hv"><?= count($rows) ?></div><div class="muted">Passengers waiting</div></div>
  <div class="wp-card"><div class="hv"><?= $blocked ?></div><div class="muted">Blocked by Meta billing</div></div>
</div>

<div class="wp-note">
  <strong>Why these did not go by themselves.</strong>
  Meta delivers a business-initiated WhatsApp message only when the WhatsApp Business Account has a
  working payment method. Until that card is accepted, a passenger who has never written to us cannot
  be reached by the system — Meta answers <span class="mono">131042</span>.
  <br>
  <strong>What works right now:</strong> tap <em>Send on WhatsApp</em>. The chat opens on this device with
  the whole message already typed; you press send, and it arrives like any personal message. Then tap
  <em>Handed over</em> so the passenger drops off this list.
</div>

<div class="tbl-scroll"><!-- 15 Oct 2026: the extra Resend button must not push a phone into a page-wide scroll -->
<table class="dt">
  <thead><tr>
    <th>PNR</th><th>Travel</th><th>Phone</th><th>Amount</th><th>Last attempt</th><th style="min-width:260px">Action</th>
  </tr></thead>
  <tbody>
  <?php if ($rows === []): ?>
    <tr><td colspan="6" class="muted" style="padding:28px;text-align:center">
      Nothing waiting — every confirmed ticket has reached its passenger.
    </td></tr>
  <?php else: foreach ($rows as $r):
      /* whatsappNumberFor() applies the booking's own country hint, so a
         Nepali number does not get a 91 glued to the front. */
      $intl   = Notify::usablePhone((string) $r['contact_phone']) !== ''
              ? Notify::whatsappNumberFor($r)
              : '';
      $acts   = $linksFor($r);
      $link   = $intl !== '' && $acts !== null ? $acts['wa'] : '';
  ?>
    <tr>
      <td class="mono">
        <a href="booking-view.php?pnr=<?= urlencode((string) $r['pnr']) ?>"><?= Security::e((string) $r['pnr']) ?></a>
        <div class="muted" style="font-size:11px"><?= (int) $r['tries'] ?> tries</div>
      </td>
      <td><?= Security::e(formatDate((string) $r['travel_date'], 'D, j M')) ?></td>
      <td class="mono"><?= Security::e((string) $r['contact_phone']) ?></td>
      <td><?= Security::e(inr((float) $r['total_amount'])) ?></td>
      <td style="font-size:11px" class="muted">
        <?= Security::e(timeAgo((string) $r['last_try'])) ?>
        <div><?= Security::e(mb_substr((string) $r['last_error'], 0, 60)) ?></div>
      </td>
      <td>
        <?php if ($canResend): ?>
          <form method="post" action="booking-view.php?pnr=<?= urlencode((string) $r['pnr']) ?>" style="display:inline">
            <?= Security::csrfField() ?>
            <input type="hidden" name="action" value="resend_wa">
            <button class="btn ghost" type="submit" title="Try the automatic WhatsApp send again">↻ Resend</button>
          </form>
        <?php endif; ?>
        <?php if ($link !== ''): ?>
          <a class="btn" href="<?= Security::e($link) ?>" target="_blank" rel="noopener">💬 Send on WhatsApp</a>
          <?php if ($acts['sms'] !== ''): ?><a class="btn ghost tka--sms" href="<?= Security::e($acts['sms']) ?>">✉️ SMS</a><?php endif; ?>
          <?php if ($canSend): ?>
            <form method="post" style="display:inline">
              <?= Security::csrfField() ?>
              <input type="hidden" name="booking_id" value="<?= (int) $r['id'] ?>">
              <button class="btn ghost" type="submit">Handed over</button>
            </form>
          <?php endif; ?>
        <?php else: ?>
          <span class="muted">no usable phone</span>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; endif; ?>
  </tbody>
</table>
</div>

<?php admin_footer(); ?>
