<?php
/**
 * admin/seat-watch.php - who looked at, held or left a seat online: history, filter, Excel and the switch (sw1, 2 Jan 2027).
 * The office only (reports.view and every sale). The rule: includes/seatwatch.php.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/seatwatch.php';
$admin = admin_boot('reports.view');
if (!Auth::seesEveryone()) { http_response_code(403); exit('Office only.'); }
$e = static fn($v): string => Security::e((string) $v);
$levels = ['all' => 'हरेक प्रयास', 'holds' => 'सिट समातेको र नतिरेको मात्र', 'off' => 'बन्द'];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    Security::requireCsrf();
    $l = is_string($_POST['level'] ?? null) ? $_POST['level'] : '';
    if (Auth::isSuperadmin() && isset($levels[$l])) {
        Settings::set('seat_watch_level', $l, 'string', 'alerts');
        Logger::audit('seat_watch.level', 'settings', 'seat_watch_level', null, ['level' => $l]);
    }
    Response::redirect('admin/seat-watch.php');
}
$g = static fn(string $k, int $n = 40): string => Security::clean(is_scalar($_GET[$k] ?? '') ? (string) ($_GET[$k] ?? '') : '', $n);
$from = Security::isValidDate($g('from', 10)) ? $g('from', 10) : date('Y-m-d', time() - 6 * 86400);
$to   = Security::isValidDate($g('to', 10)) ? $g('to', 10) : todayISO();
$w = ['w.first_at >= :f', 'w.first_at < :t'];
$p = ['f' => $from . ' 00:00:00', 't' => date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00'];
if (isset(SeatWatch::STAGES[$g('stage')])) { $w[] = 'w.stage = :g'; $p['g'] = $g('stage'); }
if ($g('src') !== '') { $w[] = 'w.source LIKE :s'; $p['s'] = ($g('src') === 'link' ? 'link:' : str_replace(['%', '_'], '', $g('src'))) . '%'; }
if (Security::isValidDate($g('trip', 10))) { $w[] = 's.travel_date = :d'; $p['d'] = $g('trip', 10); }
$seat = strtoupper($g('seat', 6));
$rows = SeatWatch::ready() ? Database::fetchAll('SELECT w.*, s.travel_date, r.from_city, r.to_city, bu.bus_number, b.pnr FROM seat_watch w JOIN schedules s ON s.id = w.schedule_id JOIN routes r ON r.id = s.route_id
    LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id) LEFT JOIN bookings b ON b.id = w.booking_id WHERE ' . implode(' AND ', $w) . ' ORDER BY w.last_at DESC LIMIT 2000', $p) : [];
foreach ($rows as $i => $r) {
    $rows[$i]['shown'] = implode(', ', array_map(static fn(string $x): string => Seats::displayLabel($x), array_filter(explode(',', (string) $r['seats']), 'strlen')));
    if ($seat !== '' && !in_array($seat, explode(', ', $rows[$i]['shown']), true)) { unset($rows[$i]); }
}
if (($_GET['format'] ?? '') === 'xlsx') {
    require_once __DIR__ . '/_export.php';
    Logger::audit('seat_watch.export', 'seat_watch', null, null, ['rows' => count($rows)]);
    shg_export_xlsx('SHG-seat-watch-' . $from . '-' . $to . '.xlsx', 'Seat watch', ['पहिलो', 'अन्तिम', 'नतिजा', 'रुट', 'यात्रा मिति', 'बस', 'सिट', 'कहाँबाट', 'नाम', 'मोबाइल', 'PNR'],
        array_map(static fn(array $r): array => [$r['first_at'], $r['last_at'], SeatWatch::STAGES[$r['stage']], $r['from_city'] . ' → ' . $r['to_city'], $r['travel_date'], $r['bus_number'], $r['shown'], SeatWatch::sourceLabel((string) $r['source']), (string) $r['full_name'], (string) $r['phone'], (string) $r['pnr']], array_values($rows)));
}
$n = array_count_values(array_column($rows, 'stage'));
$sel = static fn(string $a, string $b): string => $a === $b ? ' selected' : '';
admin_header('सिट निगरानी · Seat watch', 'seat-watch');
?>
<style>.sw form{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:0 0 14px}.sw label{font-size:13px}.sw input,.sw select{display:block;min-height:44px;font-size:16px;padding:0 10px;border:1.5px solid var(--line,#ccd5e3);border-radius:10px;background:var(--card,#fff);color:inherit}.sw .seatscroll{overflow-x:auto}.sw table{width:100%;border-collapse:collapse;min-width:760px}.sw th,.sw td{padding:9px 10px;text-align:left;border-bottom:1px solid var(--line,#e6ebf3);font-size:14px;vertical-align:top}</style>
<div class="sw">
<?php if (!SeatWatch::ready()): ?><p role="alert">Database मा <code>seat_watch</code> table छैन (upgrade-2027-01-02-sw1-seat-watch.sql)।</p><?php endif; ?>
<?php if (Auth::isSuperadmin()): ?><form method="post"><?= Security::csrfField() ?><label>कुन कुराको खबर आउने?<select name="level"><?php foreach ($levels as $k => $l): ?><option value="<?= $k ?>"<?= $sel($k, SeatWatch::level()) ?>><?= $e($l) ?></option><?php endforeach; ?></select></label><button class="btn">सेभ</button></form><?php endif; ?>
<form method="get"><label>देखि<input type="date" name="from" value="<?= $e($from) ?>"></label><label>सम्म<input type="date" name="to" value="<?= $e($to) ?>"></label><label>यात्रा मिति<input type="date" name="trip" value="<?= $e($g('trip', 10)) ?>"></label><label>सिट<input name="seat" size="5" maxlength="6" value="<?= $e($seat) ?>"></label>
<label>नतिजा<select name="stage"><option value="">सबै</option><?php foreach (SeatWatch::STAGES as $k => $l): ?><option value="<?= $k ?>"<?= $sel($k, $g('stage')) ?>><?= $e($l) ?></option><?php endforeach; ?></select></label>
<label>कहाँबाट<select name="src"><option value="">सबै</option><?php foreach (['web' => 'वेबसाइट', 'app' => 'App', 'facebook' => 'Facebook', 'whatsapp' => 'WhatsApp', 'link' => 'लिङ्क / QR'] as $k => $l): ?><option value="<?= $k ?>"<?= $sel($k, $g('src')) ?>><?= $e($l) ?></option><?php endforeach; ?></select></label>
<button class="btn">हेर्ने</button><button class="btn ghost" name="format" value="xlsx">⬇ Excel</button></form>
<p><?= count($rows) ?> जना<?php foreach (SeatWatch::STAGES as $k => $l) { if (!empty($n[$k])) { echo ' · ' . $e($l) . ' <b>' . (int) $n[$k] . '</b>'; } } ?></p>
<div class="seatscroll"><table><thead><tr><th>समय</th><th>नतिजा</th><th>बस र मिति</th><th>सिट</th><th>को</th><th>कहाँबाट</th></tr></thead><tbody>
<?php foreach (array_slice($rows, 0, 300) as $r): ?><tr><td><?= $e(date('d M, h:i A', strtotime((string) $r['last_at']))) ?></td><td><b><?= $e(SeatWatch::STAGES[$r['stage']]) ?></b><?php if ((string) $r['pnr'] !== ''): ?><br><a href="/admin/booking-view.php?pnr=<?= $e(rawurlencode((string) $r['pnr'])) ?>"><?= $e($r['pnr']) ?></a><?php endif; ?></td><td><?= $e($r['from_city'] . ' → ' . $r['to_city']) ?><br><?= $e(date('d M', strtotime((string) $r['travel_date'])) . ' · ' . $r['bus_number']) ?></td><td><?= $e($r['shown']) ?></td><td><?= $e($r['full_name'] ?: 'नाम थाहा छैन') ?><br><?= $e($r['phone']) ?></td><td><?= $e(SeatWatch::sourceLabel((string) $r['source'])) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php if (count($rows) > 300): ?><p>पहिलो ३०० देखाइएको छ। सबै Excel मा छ।</p><?php endif; ?></div>
<?php admin_footer();
