<?php
/**
 * admin/viasocket.php — 🔗 viaSocket: the app's events go to the owner's viaSocket flow (vs1, 2 Dec 2026).
 * Owner: "viasocket api key ... sab ko lagi jodeu app ma".
 *
 * Super admin only. Switch, webhook URL (https on viasocket.com / sokt.io), the viaSocket API key
 * (sealed, never shown again, sent as "authkey"), which events, names / phones on or off, a Test
 * button (one sample event, sent now) and the last 40 sends. See includes/viasocket.php.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/viasocket.php';
require_once INCLUDE_PATH . '/secretbox.php';

$admin = admin_boot();
if (!Auth::isSuperadmin()) {
    http_response_code(403);
    exit('Super admin only');
}
$e     = static fn($v): string => Security::e((string) $v);
$flash = null;
$ready = ViaSocket::ready();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = (string) ($_POST['act'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'पेज पुरानो भयो — फेरि खोल्नुहोस् · Session expired, please try again.'];
    } elseif (!Security::rateLimit('viasocket_' . $act, (string) $admin['id'], 30, 600)) {
        $flash = ['bad', 'धेरै पटक थिचियो — केही मिनेट पर्खनुहोस् · Too many tries, wait a few minutes.'];
    } else {
        try {
            if ($act === 'save') {
                $url = trim((string) ($_POST['url'] ?? ''));
                if ($url !== '' && !ViaSocket::validUrl($url)) {
                    throw new RuntimeException('यो URL viaSocket को होइन — https://flow.sokt.io/... वा https://...viasocket.com/... मात्र · Only an https viaSocket URL is accepted.');
                }
                $on     = isset($_POST['on']);
                if ($on && $url === '') {
                    throw new RuntimeException('पहिले viaSocket को Webhook URL हाल्नुहोस् · Paste the flow\'s webhook URL first.');
                }
                $picked = array_values(array_intersect(array_keys(ViaSocket::EVENTS), array_map('strval', (array) ($_POST['ev'] ?? []))));
                if ($on && $picked === []) {
                    throw new RuntimeException('कम्तीमा एउटा event छान्नुहोस् · Tick at least one event.');
                }
                $events = count($picked) === count(ViaSocket::EVENTS) ? '' : implode(',', $picked);
                $pii    = isset($_POST['pii']);
                $old = ['on' => Settings::getBool('viasocket_on', false), 'url' => Settings::getString(ViaSocket::URL_KEY, '') !== '',
                        'events' => Settings::getString('viasocket_events', ''), 'pii' => ViaSocket::piiOn()];
                Settings::set(ViaSocket::URL_KEY, $url, 'string', 'integrations', false);
                Settings::set('viasocket_events', $events, 'string', 'integrations', false);
                Settings::set('viasocket_pii_on', $pii, 'bool', 'integrations', false);
                Settings::set('viasocket_on', $on, 'bool', 'integrations', false);
                Settings::flush();
                Logger::audit('viasocket.settings', 'settings', 'viasocket', $old,
                    ['on' => $on, 'url' => $url !== '', 'events' => $events === '' ? 'all' : $events, 'pii' => $pii], 'by admin #' . (int) $admin['id']);
                $flash = ['ok', $on ? 'सेभ भयो — अब app का event viaSocket मा जान्छन् · Saved: events now go to viaSocket.' : 'सेभ भयो (बन्द छ) · Saved (off).'];
            } elseif ($act === 'key') {
                if (isset($_POST['remove'])) {
                    ViaSocket::saveKey('');
                    Logger::audit('viasocket.key_removed', 'settings', 'viasocket', null, null, 'by admin #' . (int) $admin['id']);
                    $flash = ['ok', 'Key हटाइयो · Key removed.'];
                } else {
                    $k = trim((string) ($_POST['key'] ?? ''));
                    if ($k === '') {
                        throw new RuntimeException('Key खाली छ · The key box is empty.');
                    }
                    ViaSocket::saveKey($k);
                    Logger::audit('viasocket.key_saved', 'settings', 'viasocket', null, ['tail' => '…' . substr($k, -2)], 'by admin #' . (int) $admin['id']);
                    $flash = ['ok', 'Key सुरक्षित (encrypt) गरेर सेभ भयो — फेरि देखाइँदैन · Key sealed and saved; it is never shown again.'];
                }
                Settings::flush();
            } elseif ($act === 'test') {
                $url = trim((string) ($_POST['url'] ?? '')) ?: ViaSocket::url();
                [$code, $err] = ViaSocket::test($url);
                Logger::audit('viasocket.test', 'settings', 'viasocket', null, ['code' => $code, 'ok' => $err === ''], 'by admin #' . (int) $admin['id']);
                $flash = $err === ''
                    ? ['ok', '✅ viaSocket ले लियो (HTTP ' . $code . ') — viaSocket को flow मा "test.ping" देख्नुहुनेछ · Received by viaSocket.']
                    : ['bad', '❌ पठाउन सकिएन · Not delivered: ' . $err];
            } elseif ($act === 'retry') {
                $n = ViaSocket::retryFailed();
                $flash = ['ok', $n . ' वटा फेरि पठाउन लाइनमा राखियो · queued again.'];
            }
        } catch (RuntimeException $ex) {
            $flash = ['bad', $ex->getMessage()];
        } catch (Throwable $ex) {
            Logger::error('viasocket page: ' . $ex->getMessage(), [], 'automation');
            $flash = ['bad', 'केही गडबड भयो · Something went wrong.'];
        }
    }
}

$on      = Settings::getBool('viasocket_on', false);
$url     = Settings::getString(ViaSocket::URL_KEY, '');
$evOn    = ViaSocket::events();
$pii     = ViaSocket::piiOn();
$hasKey  = ViaSocket::hasKey();
$canSeal = SecretBox::available();
$counts  = $ready ? ViaSocket::counts() : ['pending' => 0, 'sent24' => 0, 'failed24' => 0];
$rows    = [];
if ($ready) {
    try {
        $rows = Database::fetchAll("SELECT id, event, ref, status, tries, last_code, last_error, created_at, sent_at FROM hook_outbox WHERE target = :t ORDER BY id DESC LIMIT 40",
            ['t' => ViaSocket::TARGET]);
    } catch (Throwable $ex) {
        $rows = [];
    }
}
$stLabel = ['pending' => ['पर्खँदै', '#92400e', '#fef3c7'], 'sending' => ['पठाउँदै', '#1e40af', '#dbeafe'], 'sent' => ['पठाइयो', '#065f46', '#d1fae5'],
            'failed' => ['असफल', '#991b1b', '#fee2e2'], 'skipped' => ['छोडियो', '#475569', '#e2e8f0']];

admin_header('🔗 viaSocket · अरू app जोड्ने', 'viasocket');
?>
<style>
.vs-sec{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin:0 0 16px;min-width:0}
.vs-sec h3{margin:0 0 8px;font-size:15px}
.vs-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.vs-row input[type=url],.vs-row input[type=password]{flex:1 1 260px;min-height:44px;min-width:0}
.vs-row button{min-height:44px}
.vs-sw{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,230px),1fr));gap:8px;margin:8px 0}
.vs-sw label{display:flex;gap:8px;align-items:center;border:1.5px solid var(--line);border-radius:12px;padding:8px 10px;font-size:13px;min-height:44px}
.vs-sw label small{color:var(--mut);font-size:11.5px;display:block}
.vs-big{display:flex;gap:10px;align-items:center;font-size:15px;font-weight:600;min-height:44px}
.vs-stat{display:flex;flex-wrap:wrap;gap:8px;margin:6px 0 0}
.vs-stat span{border:1px solid var(--line);border-radius:999px;padding:4px 10px;font-size:12.5px}
.vs-steps{margin:0;padding-left:20px;font-size:13.5px;line-height:1.6}
.vs-tbl{width:100%;border-collapse:collapse;font-size:12.5px}
.vs-tbl th,.vs-tbl td{border-top:1px solid var(--line);padding:6px 6px;text-align:left;vertical-align:top;overflow-wrap:anywhere}
.vs-pill{border-radius:999px;padding:2px 8px;font-size:11.5px;white-space:nowrap}
.vs-note{font-size:12.5px;color:var(--mut);margin:6px 0 0}
@media (max-width:600px){.vs-tbl .vs-hide{display:none}}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>
<?php if (!$ready): ?><div class="flash bad">database मा hook_outbox table छैन — upgrade-2026-12-02-vs1-viasocket.sql चलाउनुहोस् · Run the vs1 migration first.</div><?php endif; ?>

<div class="vs-sec">
  <h3>🔗 viaSocket के हो? · What this does</h3>
  <p style="margin:0 0 8px;font-size:13.5px">नयाँ बुकिङ, टिकट पक्का, भुक्तानी, रद्द, बस छुट्यो/पुग्यो/ढिलो, नयाँ एजेन्ट — app मा जे हुन्छ त्यो viaSocket मा जान्छ। त्यहाँबाट Google Sheet, Gmail, Slack, CRM जस्ता २०००+ app मा कोड बिना पठाउन सकिन्छ।</p>
  <ol class="vs-steps">
    <li>viaSocket मा <b>New Flow</b> → Trigger मा <b>Webhook</b> छान्नुहोस् → देखिएको <b>Webhook URL</b> copy गर्नुहोस्।</li>
    <li>यहाँ तल URL paste गरेर <b>🧪 Test</b> थिच्नुहोस् — viaSocket मा "test.ping" आउँछ।</li>
    <li>viaSocket मा अर्को step थप्नुहोस् (जस्तै Google Sheet मा नयाँ लाइन) र flow <b>Publish</b> गर्नुहोस्।</li>
    <li>यहाँ <b>चालू</b> मा टिक लगाएर Save — अबदेखि हरेक event आफैं जान्छ (हरेक मिनेट)।</li>
  </ol>
  <div class="vs-stat">
    <span><?= $on && ViaSocket::url() !== '' ? '🟢 चालू · On' : '⚪ बन्द · Off' ?></span>
    <span>⏳ पर्खँदै <?= (int) $counts['pending'] ?></span>
    <span>✅ २४ घण्टामा पठाइयो <?= (int) $counts['sent24'] ?></span>
    <span>❌ २४ घण्टामा असफल <?= (int) $counts['failed24'] ?></span>
    <span>🔑 Key: <?= $hasKey ? 'सेभ छ · saved' : 'छैन · none' ?></span>
  </div>
</div>

<form method="post" class="vs-sec">
  <?= Security::csrfField() ?>
  <h3>⚙️ जोडाइ · Connection</h3>
  <label class="vs-big"><input type="checkbox" name="on" value="1" <?= $on ? 'checked' : '' ?>> चालू · Send the app's events to viaSocket</label>
  <div class="vs-row" style="margin:8px 0">
    <input type="url" name="url" value="<?= $e($url) ?>" placeholder="https://flow.sokt.io/func/scri…  (viaSocket Webhook URL)" autocomplete="off" spellcheck="false" inputmode="url">
    <button type="submit" name="act" value="test" class="btn">🧪 Test</button>
  </div>
  <p class="vs-note">https र viaSocket (viasocket.com / sokt.io) को URL मात्र — अरू कुनै ठाउँमा data जाँदैन।</p>
  <h3 style="margin-top:12px">📣 कुन event पठाउने · Events</h3>
  <div class="vs-sw">
  <?php foreach (ViaSocket::EVENTS as $ev => $nm): ?>
    <label><input type="checkbox" name="ev[]" value="<?= $e($ev) ?>" <?= in_array($ev, $evOn, true) ? 'checked' : '' ?>><span><?= $e($nm[0]) ?><small><?= $e($nm[1]) ?> · <?= $e($ev) ?></small></span></label>
  <?php endforeach; ?>
  </div>
  <label class="vs-big" style="font-weight:400;font-size:13.5px"><input type="checkbox" name="pii" value="1" <?= $pii ? 'checked' : '' ?>> यात्रुको नाम, फोन, email पनि पठाउने · Include names / phone / email</label>
  <p class="vs-note">बन्द गरे PNR, रुट, मिति, सिट, रकम मात्र जान्छ।</p>
  <div class="vs-row" style="margin-top:10px"><button type="submit" name="act" value="save" class="btn btn-primary">💾 Save</button></div>
</form>

<form method="post" class="vs-sec" autocomplete="off">
  <?= Security::csrfField() ?>
  <input type="hidden" name="act" value="key">
  <h3>🔑 viaSocket API key</h3>
  <?php if (!$canSeal): ?>
    <div class="flash bad"><?= $e(SecretBox::whyNot()) ?></div>
  <?php else: ?>
  <p class="vs-note" style="margin:0 0 8px">Key encrypt गरेर राखिन्छ, फेरि कहिल्यै देखाइँदैन; viaSocket मा पठाउँदा "authkey" header मा मात्र जान्छ। <?= $hasKey ? '<b>अहिले सेभ छ।</b>' : '' ?></p>
  <div class="vs-row">
    <input type="password" name="key" placeholder="<?= $hasKey ? '•••••••• (नयाँ key ले पुरानो बदलिन्छ)' : 'viaSocket API key' ?>" autocomplete="new-password" spellcheck="false">
    <button type="submit" class="btn">💾 Key सेभ</button>
    <?php if ($hasKey): ?><button type="submit" name="remove" value="1" class="btn" onclick="return confirm('Key हटाउने?')">🗑 हटाउ</button><?php endif; ?>
  </div>
  <?php endif; ?>
</form>

<div class="vs-sec">
  <div class="vs-row" style="justify-content:space-between"><h3 style="margin:0">🧾 पछिल्लो ४० · Last 40 sends</h3>
  <?php if ((int) $counts['failed24'] > 0 || array_filter($rows, static fn(array $r): bool => $r['status'] === 'failed')): ?>
    <form method="post" style="margin:0"><?= Security::csrfField() ?><button type="submit" name="act" value="retry" class="btn">🔁 असफल फेरि पठाउ</button></form>
  <?php endif; ?></div>
  <?php if ($rows === []): ?>
    <p class="vs-note">अहिलेसम्म केही पठाइएको छैन · Nothing sent yet.</p>
  <?php else: ?>
  <div style="overflow-x:auto;max-width:100%">
  <table class="vs-tbl">
    <tr><th>समय</th><th>Event</th><th>PNR / ट्रिप</th><th>स्थिति</th><th class="vs-hide">HTTP / त्रुटि</th></tr>
    <?php foreach ($rows as $r): $st = $stLabel[(string) $r['status']] ?? [(string) $r['status'], '#334155', '#e2e8f0']; ?>
    <tr>
      <td><?= $e(date('j M H:i', strtotime((string) ($r['sent_at'] ?: $r['created_at'])))) ?></td>
      <td><?= $e(ViaSocket::EVENTS[(string) $r['event']][0] ?? (string) $r['event']) ?></td>
      <td><?= $e((string) $r['ref']) ?></td>
      <td><span class="vs-pill" style="color:<?= $e($st[1]) ?>;background:<?= $e($st[2]) ?>"><?= $e($st[0]) ?></span><?= (int) $r['tries'] > 1 ? ' <small>×' . (int) $r['tries'] . '</small>' : '' ?></td>
      <td class="vs-hide"><?= $e(trim(($r['last_code'] ? (string) $r['last_code'] . ' ' : '') . (string) ($r['last_error'] ?? ''))) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  </div>
  <?php endif; ?>
</div>
<?php admin_footer();
