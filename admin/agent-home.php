<?php
/**
 * admin/agent-home.php — मेरो हिसाब · the agent's wallet-style home (26 Nov 2026, fx1).
 *
 * One phone screen for an agent's whole day: the Book-ticket button, what is
 * due to the office, the credit limit used, today and this month, the last
 * five tickets and the shortcuts to the pages that already exist.
 *
 * 30 Nov 2026 (bank1): the agent's own home also carries "🏦 कम्पनीलाई तिर्नुहोस् · Pay the
 * company" (admin/_agent-pay.php): the company UPI / Nepal QR / bank account with the agent's
 * AGT reference and an "I paid" button to the report form on admin/agent-deposits.php (this page
 * still has no POST handler and no POST form). Switch agent_pay_card_on (default 1).
 *
 * crew1 (owner 30 Nov 2026): the agent's own home also carries "📍 ड्युटीमा छु · On duty - share my
 * location": a one-time notice, then the phone's GPS (watchPosition) goes in a small batch every
 * live_ping_sec seconds to admin/api/agent-location.php (self only, CSRF) and the office sees the agent
 * on admin/map.php (permission staff.location). Off = the watch stops and the place is emptied.
 * Switch agent_loc_on (default 1); includes/stafflocation.php. This page still has no POST handler.
 *
 * READ-ONLY. There is no POST handler here and no money logic: every figure
 * comes from AgentReport::home(), which only repeats what AgentWallet
 * (headcount, netPosition), AgentStatement (the month's statement) and
 * AgentCredit (limit / hold) already say - so this page and the statement can
 * never show two different numbers.
 *
 * WHO SEES WHAT - the same rule as admin/agent.php:
 *   - an agent (admins.role = 'agent') sees only their own figures;
 *     Auth::bookingScopeAdminId() pins them to self whatever ?agent= says;
 *   - an office user needs commissions.view; with dashboard.view they may open
 *     a real agent with ?agent=<id> (supervision). Without one picked they get
 *     the "this is the agent page" notice and the agent picker.
 *
 * Switch: agent_home_on (bool, default 1). Off = this page forwards to
 * admin/agent.php and nothing else changes.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
// Office viewers need the commissions permission — an agent sees their own
// home, but counter/support roles must not read other sellers' money.
if (!Auth::isCounterAgent()) { Auth::requireAdmin('commissions.view'); }
require_once INCLUDE_PATH . '/agentreport.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/agentstatement.php';
require_once INCLUDE_PATH . '/agentcredit.php';
require_once INCLUDE_PATH . '/stafflocation.php';

$e            = static fn($v): string => Security::e((string) $v);
$selfId       = (int) ($admin['id'] ?? 0);
$isAgent      = Auth::isCounterAgent();
$isSupervisor = Auth::can('dashboard.view');
$viewId       = $isAgent ? $selfId : 0;

// A supervisor may look at a real agent's home; nobody else can pass ?agent=.
if (!$isAgent && $isSupervisor && isset($_GET['agent']) && (int) $_GET['agent'] > 0 && AgentWallet::isAgentRow((int) $_GET['agent'])) {
    $viewId = (int) $_GET['agent'];
}
// An agent's own-book scope wins even if a custom permission grants dashboard access.
$scopeId = Auth::bookingScopeAdminId();
if ($scopeId !== null) { $viewId = $scopeId; }
$isOwn = $viewId > 0 && $viewId === $selfId;

if (!Settings::getBool('agent_home_on', true)) {
    Response::redirect('admin/agent.php' . (!$isOwn && $viewId > 0 ? '?agent=' . $viewId : ''));
}

/* ---- office user with no agent picked: say what this page is ---------- */
if ($viewId <= 0) {
    $agentList = $isSupervisor
        ? Database::fetchAll("SELECT id, username, full_name FROM admins WHERE role = 'agent' AND is_active = 1 ORDER BY full_name, username")
        : [];
    admin_header('एजेन्टको हिसाब · Agent home', 'agent-home');
    echo '<div class="panel" style="padding:16px 18px">'
       . '<p style="margin:0 0 6px;font-weight:800;font-size:16px">यो एजेन्टको पेज हो · This is the agent page</p>'
       . '<p class="muted" style="margin:0 0 12px;font-size:13.5px">एजेन्टले आफ्नो फोनमा यही देख्छ — आजको टिकट, कमिसन र अफिसलाई तिर्न बाँकी। '
       . 'An agent sees this on the phone: today, commission and what is due to the office.</p>';
    if ($agentList !== []) {
        echo '<form method="get" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">'
           . '<label for="ahPick" style="font-size:13px;font-weight:700">एजेन्ट छान्नुहोस् · Pick an agent</label>'
           . '<select id="ahPick" name="agent" onchange="this.form.submit()" style="min-height:44px;font-size:16px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);max-width:100%">'
           . '<option value="">—</option>';
        foreach ($agentList as $a) {
            echo '<option value="' . (int) $a['id'] . '">' . $e($a['full_name'] ?: $a['username']) . '</option>';
        }
        echo '</select><noscript><button class="btn" type="submit">Open</button></noscript></form>';
    } else {
        echo '<a class="btn" href="/admin/agents.php">Agents register →</a>';
    }
    echo '</div>';
    admin_footer();
    exit;
}

$viewing = Database::fetch('SELECT id, username, full_name, is_active FROM admins WHERE id = :id', ['id' => $viewId]) ?? [];
$h       = AgentReport::home($viewId);

$net      = (float) $h['net']['net'];
$cash     = (float) $h['net']['cash'];
$comm     = (float) $h['net']['commission'];
$credit   = $h['credit'];
$blocked  = $h['refusal'] !== null;
$canBook  = $isOwn && Auth::isSellingStaff();
$q        = $isOwn ? '' : '?agent=' . $viewId;            // office links keep the agent
$isNpDesk = (string) $h['desk']['currency'] !== 'INR';
$local    = static fn(float $inr): string => SellerDay::money($inr, $h['desk']);
$office   = $h['office'];
$telHref  = 'tel:' . (preg_replace('/[^0-9+]/', '', (string) $office['call']) ?? '');
$waDigits = preg_replace('/\D/', '', (string) $office['wa']) ?? '';
$waHref   = $waDigits !== '' ? 'https://wa.me/' . $waDigits : '';   // fx4: no office WhatsApp set -> no button (a bare wa.me/ opened an empty chat)
$netCls   = $net > 0.5 ? 'owes' : ($net < -0.5 ? 'credit' : 'square');
$kycText  = ['submitted' => 'KYC जाँच हुँदैछ · KYC being checked', 'rejected' => 'KYC मिलेन — फेरि पठाउनुहोस् · KYC rejected, send again'][(string) $h['kyc']]
    ?? 'KYC बाँकी · KYC pending';
$req      = is_array($h['payoutReq']) ? $h['payoutReq'] : null;
$amountOf = static function (array $b): string {
    $inr = (float) $b['total_amount'];
    return Ticket::isNprSale($b) ? Ticket::money($b, $inr) : inr($inr);
};
/* wc1 MO-6 (2 Dec 2026): the commission figures count up once (assets/js/37-motion.js), only while
   motion_countup_on is on. Off = no attribute and no script: the page exactly as before. The script
   ends on the server's own text, never on a recomputed figure. */
$ahCount = Settings::getBool('motion_countup_on', false);
$ahCu    = static fn(float $v): string => $ahCount ? ' data-shm-count="' . number_format($v, 2, '.', '') . '"' : '';

admin_header($isOwn ? 'मेरो हिसाब · My home' : 'एजेन्टको हिसाब · ' . (string) ($viewing['full_name'] ?: ($viewing['username'] ?? '')), 'agent-home');
echo LiveSync::anchor('agent:' . $viewId, 'pill');
// admin_header() already shows the limit / hold banner to the agent themself; an office viewer gets it here.
if (!$isOwn) { echo AgentCredit::bannerHtml($viewId); }
?>
<style>
/* agent-home: one column on a phone, colours from the theme tokens only (light + dark). */
.ah{max-width:720px;margin:0 auto}
.ah-who{display:flex;flex-wrap:wrap;gap:6px 10px;align-items:center;margin:0 0 12px;font-size:13px;color:var(--mut)}
.ah-who b{color:var(--ink);font-size:15px}
.ah-tag{display:inline-block;padding:3px 9px;border:1px solid var(--line);border-radius:99px;background:var(--head);color:var(--ink);font-size:12px;font-weight:700}
.ah-book{display:flex;align-items:center;justify-content:center;gap:10px;min-height:60px;padding:12px 16px;margin:0 0 12px;border-radius:16px;background:var(--orange);color:#fff;font-size:19px;font-weight:800;text-decoration:none;box-shadow:0 6px 18px rgba(18,38,78,.18)}
.ah-book small{font-size:13px;font-weight:700;opacity:.92}
.ah-book.off{background:var(--head);color:var(--mut);border:1px dashed var(--line);box-shadow:none}
.ah-row{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:0 0 12px}
.ah-btn{display:flex;align-items:center;justify-content:center;gap:8px;min-height:48px;padding:10px 12px;border-radius:12px;border:1px solid var(--line);background:var(--card);color:var(--ink);font-size:14px;font-weight:700;text-decoration:none;text-align:center;line-height:1.25}
.ah-btn small{display:block;font-size:11.5px;font-weight:600;color:var(--mut)}
.ah-btn.go{background:var(--navy);border-color:var(--navy);color:#fff}
.ah-kyc{display:flex;align-items:center;gap:8px;min-height:44px;padding:8px 12px;margin:0 0 12px;border-radius:12px;border:1px solid var(--orange);background:var(--card);color:var(--ink);font-size:13.5px;font-weight:700;text-decoration:none}
.ah-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;margin:0 0 12px}
.ah-k{font-size:12px;font-weight:700;color:var(--mut)}
.ah-v{font-size:32px;font-weight:800;line-height:1.15;font-variant-numeric:tabular-nums;color:var(--ink);overflow-wrap:anywhere}
.ah-card.owes .ah-v{color:#c0392b}.ah-card.credit .ah-v{color:#0a8b4b}
.ah-s{font-size:12.5px;color:var(--mut);margin-top:2px}
.ah-kv{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
.ah-kv div{background:var(--head);border:1px solid var(--line);border-radius:12px;padding:10px 12px;min-width:0}
.ah-kv span{display:block;font-size:11.5px;font-weight:700;color:var(--mut)}
.ah-kv b{font-size:18px;font-variant-numeric:tabular-nums;color:var(--ink);overflow-wrap:anywhere}
.ah-bar{height:10px;border-radius:99px;background:var(--line);overflow:hidden;margin-top:6px}
.ah-bar span{display:block;height:100%;background:#0a8b4b}
.ah-bar.warn span{background:var(--orange)}.ah-bar.full span{background:#c0392b}
.ah-hold{margin-top:10px;padding:10px 12px;border-radius:12px;border:1px solid #c0392b;color:var(--ink);font-size:13px;font-weight:700}
.ah-tiles{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:0 0 12px}
.ah-tile{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;min-width:0}
.ah-tile .n{font-size:24px;font-weight:800;line-height:1.2;color:var(--ink);font-variant-numeric:tabular-nums}
.ah-tile dl{margin:8px 0 0;display:grid;grid-template-columns:1fr auto;gap:4px 8px;font-size:13px}
.ah-tile dt{color:var(--mut)}.ah-tile dd{margin:0;font-weight:800;color:var(--ink);text-align:right;font-variant-numeric:tabular-nums}
.ah-h{margin:16px 0 8px;font-size:15px;font-weight:800;color:var(--ink)}
.ah-t{display:block;background:var(--card);border:1px solid var(--line);border-radius:14px;padding:12px 14px;margin:0 0 8px;color:var(--ink);text-decoration:none}
.ah-t-top{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}
.ah-t-top b{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:14px}
.ah-t-mid{font-size:13.5px;margin-top:4px;overflow-wrap:anywhere}
.ah-t-bot{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;font-size:12.5px;color:var(--mut);margin-top:4px}
.ah-t-bot b{color:var(--ink);font-size:14px}
.ah-note{font-size:12px;color:var(--mut);margin:0 0 12px}
@media(max-width:380px){.ah-v{font-size:28px}.ah-tile{padding:12px}.ah-tile .n{font-size:21px}.ah-btn{font-size:13.5px;padding:8px}}
</style>
<?php /* mg3-p6: no Sajilo home here any more - Home (home.php) draws it, and this page is the agent's Wallet / account (Sajilo Wallet button), so it opens straight on the figures */ ?>

<div class="ah">
  <p class="ah-who">
    <b><?= $e($viewing['full_name'] ?: ($viewing['username'] ?? '')) ?></b>
    <?php if ((string) $h['code'] !== ''): ?><span class="ah-tag"><?= $e($h['code']) ?></span><?php endif; ?>
    <?php if ((string) $h['rate'] !== ''): ?><span class="ah-tag">कमिसन · <?= $e($h['rate']) ?></span><?php endif; ?>
    <span><?= $e($h['dateLabel']) ?></span>
    <?php if (!$isOwn): ?><span class="ah-tag">अफिसको दृश्य · office view</span><?php endif; ?>
  </p>

  <?php if ($canBook && !$blocked): ?>
    <a class="ah-book" id="ahBook" href="<?= Security::e(Auth::sellUrl()) ?>">🎟️ टिकट काट्नुहोस् <small>Book ticket</small></a>
  <?php elseif ($canBook): ?>
    <div class="ah-book off" id="ahBook" role="status">⛔ अहिले टिकट काट्न मिल्दैन <small>Selling is stopped</small></div>
    <div class="ah-row">
      <a class="ah-btn go" href="<?= $e($telHref) ?>">📞 अफिसमा फोन<small style="color:#fff;opacity:.85"><?= $e($office['call']) ?></small></a>
      <?php if ($waHref !== ''): ?><a class="ah-btn" href="<?= $e($waHref) ?>" target="_blank" rel="noopener">💬 WhatsApp<small>अफिस · office</small></a><?php endif; ?>
    </div>
  <?php endif; ?>

  <?php if (!$h['kycOk']): ?>
    <?php if ($isOwn): ?>
      <a class="ah-kyc" id="ahKyc" href="/me/">🪪 <?= $e($kycText) ?> →</a>
    <?php else: ?>
      <div class="ah-kyc" id="ahKyc">🪪 <?= $e($kycText) ?></div>
    <?php endif; ?>
  <?php endif; ?>

  <?php
  /* journey1 (owner 30 Nov, #56a): 📞 the passengers this agent must phone before the bus (own sales only;
     includes/pickupcalls.php). Shown only when the list exists on this server and the agent holds pickups.call. */
  if ($isOwn && $isAgent && Auth::can('pickups.call') && is_file(INCLUDE_PATH . '/pickupcalls.php')):
      require_once INCLUDE_PATH . '/pickupcalls.php';
      if (PickupCalls::enabled()):
          $pcCount = PickupCalls::openCountFor($admin); ?>
  <a class="ah-card" id="ahCalls" href="/admin/pickup-calls.php"
     style="display:flex;align-items:center;gap:12px;text-decoration:none;color:var(--ink);min-height:64px<?= $pcCount > 0 ? ';border-color:#0a8b4b;box-shadow:0 5px 0 -1px #0a8b4b' : '' ?>">
    <span style="font-size:30px;line-height:1">📞</span>
    <b style="flex:1 1 auto;min-width:0;font-size:15px">आज फोन गर्नुपर्ने यात्रु<small style="display:block;font-size:12px;font-weight:600;color:var(--mut)">Calls due · बस आउनुभन्दा अगाडि · before the bus</small></b>
    <span style="min-width:44px;height:44px;border-radius:22px;display:flex;align-items:center;justify-content:center;font:900 20px/1 system-ui,sans-serif;<?= $pcCount > 0 ? 'background:#0a8b4b;color:#fff' : 'background:var(--head);color:var(--mut)' ?>"><?= (int) $pcCount ?></span>
  </a>
  <?php endif; endif; ?>

  <?php
  /* crew1 (owner 30 Nov): 📍 On duty - share my location. Only the agent's own home, only while they
     choose On duty; the page sends the place, the office map shows it (staff.location). */
  if ($isOwn && $isAgent && StaffLocation::enabled() && StaffLocation::tableReady()):
      $alSt   = StaffLocation::state($selfId);
      $alDays = StaffLocation::keepDays();
      $alCfg  = ['url' => '/admin/api/agent-location.php', 'on' => $alSt['onDuty'], 'consent' => $alSt['consent'],
                 'ping' => StaffLocation::pingSeconds(), 'csrf' => Security::csrfToken()]; ?>
  <style>
  .al.on{border-color:#0a8b4b}
  .al-top{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
  .al-top b{font-size:15px;color:var(--ink);flex:1 1 180px;min-width:0}
  .al-top b small{display:block;font-size:12px;font-weight:600;color:var(--mut)}
  .al-sw{min-height:48px;min-width:120px;padding:10px 16px;border-radius:12px;border:1px solid var(--line);background:var(--head);color:var(--ink);font:800 15px/1.2 system-ui,sans-serif;cursor:pointer}
  .al.on .al-sw{background:#0a8b4b;border-color:#0a8b4b;color:#fff}
  .al-st{margin-top:8px;font-size:13px;color:var(--ink);overflow-wrap:anywhere}
  .al-st.bad{color:#c0392b;font-weight:700}
  .al-note{margin-top:6px;font-size:12px;color:var(--mut)}
  .al-ok{margin-top:10px;padding:12px;border-radius:12px;border:1px solid var(--orange);background:var(--head);font-size:13px;color:var(--ink)}
  .al-ok ul{margin:6px 0 10px;padding-left:18px}
  .al-ok .ah-row{margin:0}
  .al-ok button{min-height:44px;border-radius:10px;border:1px solid var(--line);background:var(--card);color:var(--ink);font:700 14px/1.2 system-ui,sans-serif;cursor:pointer}
  .al-ok button.go{background:var(--navy);border-color:var(--navy);color:#fff}
  </style>
  <div class="ah-card al<?= $alSt['onDuty'] ? ' on' : '' ?>" id="ahLoc">
    <div class="al-top">
      <b>📍 ड्युटीमा छु — मेरो लोकेसन पठाउने<small>On duty - share my location</small></b>
      <button type="button" class="al-sw" id="alSw" role="switch" aria-checked="<?= $alSt['onDuty'] ? 'true' : 'false' ?>"><?= $alSt['onDuty'] ? 'ON · चालू' : 'OFF · बन्द' ?></button>
    </div>
    <div class="al-st" id="alSt" aria-live="polite"><?= $alSt['onDuty'] ? 'लोकेसन खोज्दै… · Finding your location…' : 'अफ ड्युटी — केही पठाइँदैन · Off duty: nothing is sent.' ?></div>
    <div class="al-ok" id="alOk" hidden>
      <b>एक पटकको सूचना · One-time notice</b>
      <ul>
        <li>ड्युटीमा हुँदा मात्र लोकेसन जान्छ · Only while you are On duty.</li>
        <li>अफिसले तपाईंको पछिल्लो ठाउँ नक्सामा देख्छ · The office sees your last place on the map.</li>
        <li>पुरानो रेकर्ड <?= (int) $alDays ?> दिनपछि मेटिन्छ · Old records are erased after <?= (int) $alDays ?> days.</li>
        <li>"OFF" थिच्दा तुरुन्तै रोकिन्छ · Tap OFF to stop at once.</li>
      </ul>
      <div class="ah-row"><button type="button" class="go" id="alAgree">✅ म सहमत छु · I agree</button><button type="button" id="alNo">रद्द · Cancel</button></div>
    </div>
    <div class="al-note">एप वा स्क्रिन बन्द हुँदा लोकेसन जाँदैन — ड्युटीमा एप खुला राख्नुहोस्। · Sharing pauses when the app or screen is closed.</div>
  </div>
  <script>
  (function () {
    var C = <?= json_encode($alCfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var card = document.getElementById('ahLoc'), sw = document.getElementById('alSw'), st = document.getElementById('alSt'),
        ok = document.getElementById('alOk'), watch = null, timer = null, q = [], busy = false, lastAcc = null, batt = null, sentAt = 0;
    var OFF = 'अफ ड्युटी — केही पठाइँदैन · Off duty: nothing is sent.', FIND = '📡 लोकेसन खोज्दै… · Finding your location…';
    function say(t, bad){ st.textContent = t; st.classList.toggle('bad', !!bad); }
    function hms(ms){ try { return new Date(ms).toLocaleTimeString('en-GB', { timeZone: 'Asia/Kolkata', hour: '2-digit', minute: '2-digit', second: '2-digit' }); } catch (e) { return ''; } }
    function paint(){
      card.classList.toggle('on', C.on); sw.setAttribute('aria-checked', C.on ? 'true' : 'false');
      sw.textContent = C.on ? 'ON · चालू' : 'OFF · बन्द';
    }
    function post(body){
      return fetch(C.url, { method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': C.csrf, 'Accept': 'application/json' }, body: JSON.stringify(body) })
        .then(function(r){ return r.json().catch(function(){ return { ok: false, error: 'HTTP ' + r.status }; }); });
    }
    /* one small batch every live_ping_sec seconds (and the first fix at once); a failed batch stays queued */
    function flush(){
      if (!C.on || busy || !q.length || document.hidden) return;
      busy = true;
      var batch = q.slice(0, 60), body = { action: 'ping', points: batch };
      if (batt != null) body.battery = batt;
      post(body).then(function(d){
        if (d && d.ok) {
          q.splice(0, batch.length); sentAt = Date.now();
          /* crew1 review: the server keeps only fixes within 100 m taken after "On" - say so when none was kept */
          if (d.data && d.data.stored === 0) say('📡 GPS ठीक छैन, यो पटक सेभ भएन · Location not accurate enough, not saved this time', true);
          else say('✅ पठाइयो ' + hms(sentAt) + (lastAcc != null ? ' · ±' + lastAcc + ' m' : '') + ' · Sent');
        } else if (d && d.why === 'off_duty') {
          stop(); C.on = false; paint(); say(OFF);
        } else {
          say('⚠ पठाउन सकिएन, फेरि प्रयास हुन्छ · Not sent, will retry' + (d && d.error ? ' (' + d.error + ')' : ''), true);
        }
      }).catch(function(){ say('⚠ इन्टरनेट छैन, फेरि प्रयास हुन्छ · No internet, will retry', true); })
        .then(function(){ busy = false; });
    }
    function onFix(p){
      var c = p.coords; lastAcc = c.accuracy != null ? Math.round(c.accuracy) : null;
      q.push({ lat: c.latitude, lng: c.longitude, acc: c.accuracy, kmh: c.speed != null && c.speed >= 0 ? c.speed * 3.6 : null, t: p.timestamp || Date.now() });
      if (q.length > 60) q.splice(0, q.length - 60);
      if (lastAcc != null && lastAcc > 100) say('📡 GPS कमजोर (±' + lastAcc + ' m) — खुला ठाउँमा जानुहोस् · Weak GPS, move to open sky', true);
      if (!sentAt) flush();
    }
    function onErr(e){
      if (e && e.code === 1) say('⚠ फोनमा यो एपलाई लोकेसन अनुमति दिनुहोस् · Allow location for this app in the phone settings', true);
      else if (!sentAt) say(FIND);   // a watch timeout while standing still must not hide the last "Sent"
    }
    /* crew1 review: a phone that is standing still often gives watchPosition NO new fix, so nothing was
       sent and the office pin went grey ("40 min ago") while the agent was right there on duty. Each tick
       with an empty queue asks for one fresh fix and sends it. */
    function tick(){
      if (!C.on || document.hidden) return;
      if (q.length) { flush(); return; }
      try {
        navigator.geolocation.getCurrentPosition(function(p){ if (C.on && watch != null) { onFix(p); flush(); } }, function(){},
          { enableHighAccuracy: true, maximumAge: 5000, timeout: 20000 });
      } catch (e) {}
    }
    function start(){
      if (!('geolocation' in navigator)) { say('⚠ यो फोनबाट लोकेसन पठाउन मिल्दैन · This phone cannot share location', true); return; }
      if (watch == null) watch = navigator.geolocation.watchPosition(onFix, onErr, { enableHighAccuracy: true, maximumAge: 15000, timeout: 30000 });
      if (timer == null) timer = setInterval(tick, Math.max(10, +C.ping || 15) * 1000);
      if (navigator.getBattery) navigator.getBattery().then(function(b){ batt = Math.round(b.level * 100); b.addEventListener('levelchange', function(){ batt = Math.round(b.level * 100); }); }).catch(function(){});
    }
    function stop(){
      if (watch != null) { navigator.geolocation.clearWatch(watch); watch = null; }
      if (timer != null) { clearInterval(timer); timer = null; }
      q = []; sentAt = 0;
    }
    function duty(on, consent){
      sw.disabled = true;
      var body = { action: 'duty', on: on }; if (consent) body.consent = true;
      post(body).then(function(d){
        if (d && d.ok) {
          C.on = !!d.data.onDuty; if (consent) C.consent = true;
          paint();
          if (C.on) { say(FIND); start(); } else { stop(); say(OFF); }
        } else if (d && d.why === 'consent') { ok.hidden = false; }
        else { say('⚠ ' + (d && d.error ? d.error : 'फेरि प्रयास गर्नुहोस् · Try again'), true); }
      }).catch(function(){ say('⚠ इन्टरनेट छैन · No internet, try again', true); })
        .then(function(){ sw.disabled = false; });
    }
    sw.addEventListener('click', function(){
      if (C.on) { stop(); duty(false); return; }   // off: the watch stops at once, even before the answer
      if (!C.consent) { ok.hidden = false; document.getElementById('alAgree').focus(); return; }
      duty(true);
    });
    document.getElementById('alAgree').addEventListener('click', function(){ ok.hidden = true; duty(true, true); });
    document.getElementById('alNo').addEventListener('click', function(){ ok.hidden = true; });
    document.addEventListener('visibilitychange', function(){ if (!document.hidden && C.on) flush(); });
    window.addEventListener('online', flush);
    if (C.on) start();   // reopened while on duty: carry on
  })();
  </script>
  <?php endif; ?>

  <!-- wallet: what is due, from the ledger (AgentWallet::netPosition = the statement's closing) -->
  <div class="ah-card <?= $netCls ?>" id="ahWallet">
    <div class="ah-k"><?php if ($netCls === 'owes'): ?>अफिसलाई तिर्न बाँकी · Due to office<?php elseif ($netCls === 'credit'): ?>अफिसबाट पाउन बाँकी · Office owes you<?php else: ?>हिसाब मिलेको छ · Settled<?php endif; ?></div>
    <div class="ah-v" data-ah="net"><?= $e(inr(abs($net))) ?></div>
    <div class="ah-s"><?= $e($h['owesNe']) ?><?php if ($isNpDesk && abs($net) >= 0.5): ?> · ≈ <?= $e($local(abs($net))) ?><?php endif; ?></div>
    <div class="ah-kv">
      <div><span>हातमा नगद · Cash held</span><b data-ah="cash"><?= $e(inr(max(0.0, $cash))) ?></b></div>
      <?php if ($comm >= 0): ?>
        <div><span>कमिसन पाउन बाँकी · Commission due</span><b data-ah="commission"<?= $ahCu($comm) ?>><?= $e(inr($comm)) ?></b></div>
      <?php else: ?>
        <div><span>अग्रिम कट्न बाँकी · Advance to recover</span><b data-ah="commission"<?= $ahCu(-$comm) ?>><?= $e(inr(-$comm)) ?></b></div>
      <?php endif; ?>
    </div>
    <?php if ((float) $credit['limit'] > 0.009):
      $ahPct = max(0, min(100, (int) $credit['pct']));
      $ahBar = $credit['blocked'] ? 'full' : ($credit['warn'] ? 'warn' : ''); ?>
      <div style="margin-top:12px" id="ahLimit">
        <div class="ah-k">सीमा · Credit limit — <?= $e(inr((float) $credit['outstanding'])) ?> / <?= $e(inr((float) $credit['limit'])) ?> (<?= (int) $credit['pct'] ?>%)</div>
        <div class="ah-bar <?= $ahBar ?>" role="img" aria-label="<?= (int) $credit['pct'] ?>% of the credit limit used"><span style="width:<?= $ahPct ?>%"></span></div>
      </div>
    <?php endif; ?>
    <?php if (!empty($credit['held'])): ?>
      <div class="ah-hold" id="ahHold">⛔ अफिसले बिक्री रोकेको छ · Selling stopped by the office<?= (string) $credit['holdReason'] !== '' ? ' — ' . $e($credit['holdReason']) : '' ?></div>
    <?php endif; ?>
    <?php if ((int) $credit['overdueDays'] > 0): ?>
      <div class="ah-s" style="margin-top:8px">⏰ नगद बुझाउन <?= (int) $credit['overdueDays'] ?> दिन ढिलो · cash handover <?= (int) $credit['overdueDays'] ?> day(s) late</div>
    <?php endif; ?>
  </div>

  <?php
  /* bank1 (30 Nov 2026): 🏦 Pay the company - the company UPI / Nepal QR / bank account with the
     agent's AGT reference, and an "I paid" button to admin/agent-deposits.php (the office confirms). */
  if ($isOwn && $isAgent && is_file(__DIR__ . '/_agent-pay.php') && Settings::getBool('agent_pay_card_on', true)):
      require_once __DIR__ . '/_agent-pay.php';
      if (isset($_SESSION['agd_flash']) && is_array($_SESSION['agd_flash']) && count($_SESSION['agd_flash']) === 2):
          $ahF = $_SESSION['agd_flash'];
          unset($_SESSION['agd_flash']); ?>
    <div class="ah-hold" role="status" style="border-color:<?= (string) $ahF[0] === 'ok' ? '#0a8b4b' : '#c0392b' ?>;margin:0 0 12px"><?= $e((string) $ahF[1]) ?></div>
  <?php endif;
      echo agent_pay_css();
      echo agent_pay_card($selfId, 'home');
  elseif (!$isOwn && Auth::can('commissions.view') && is_file(__DIR__ . '/agent-deposits.php')): ?>
    <div class="ah-row"><a class="ah-btn" href="/admin/agent-deposits.php">🏦 एजेन्ट बैंक जम्मा<small>Agent bank deposits</small></a></div>
  <?php endif; ?>

  <!-- today / this month -->
  <div class="ah-tiles">
    <div class="ah-tile" id="ahToday">
      <div class="ah-k">आज · Today</div>
      <div class="n"><?= (int) $h['today']['tickets'] ?> टिकट · <?= (int) $h['today']['heads'] ?> जना</div>
      <dl>
        <dt>टिकट मूल्य<br><small>ticket value</small></dt><dd data-ah="today-sales"><?= $e(inr((float) $h['today']['sales'])) ?></dd>
        <dt>कमिसन<br><small>commission</small></dt><dd data-ah="today-commission"<?= $ahCu((float) $h['today']['commission']) ?>><?= $e(inr((float) $h['today']['commission'])) ?></dd>
      </dl>
    </div>
    <div class="ah-tile" id="ahMonth">
      <div class="ah-k">यो महिना · This month</div>
      <div class="n"><?= (int) $h['month']['tickets'] ?> टिकट · <?= (int) $h['month']['heads'] ?> जना</div>
      <dl>
        <dt>टिकट मूल्य<br><small>ticket value</small></dt><dd data-ah="month-sales"><?= $e(inr((float) $h['month']['sales'])) ?></dd>
        <dt>कमिसन<br><small>commission</small></dt><dd data-ah="month-commission"<?= $ahCu((float) $h['month']['commission']) ?>><?= $e(inr((float) $h['month']['commission'])) ?></dd>
      </dl>
    </div>
  </div>
  <p class="ah-note">
    टिकट र मूल्य: काटेको मितिअनुसार (बाँकी / पे-एट-बोर्डिङ सहित)। कमिसन: स्टेटमेन्टअनुसार, <?= $e(formatDate((string) $h['monthFrom'], 'j M')) ?> – <?= $e(formatDate((string) $h['date'], 'j M Y')) ?>।
    <span>Tickets by the day they were cut; commission as on the statement.</span>
    <?php if ($isNpDesk): ?><br>हिसाब INR (₹) मा राखिन्छ · the account is kept in INR<?php endif; ?>
    <?php if (!$h['balanced']): ?><br>⚠️ स्टेटमेन्ट मिलेन — अफिसलाई भन्नुहोस् · the statement does not balance, tell the office<?php endif; ?>
  </p>

  <?php
  /* wc1 (2 Dec 2026): card slots. Each admin/_ah-card-NN-*.php checks its own switch and prints
     nothing while it is off (10 earnings, 20 payout requests, 30 return leads), so new agent
     cards never need another edit here. They run in this scope ($viewId, $isOwn, $q). */
  foreach (glob(__DIR__ . '/_ah-card-*.php') ?: [] as $ahCard) {
      include $ahCard;
  }
  ?>

  <!-- last five tickets -->
  <h2 class="ah-h">पछिल्ला ५ टिकट · Last 5 tickets</h2>
  <?php if ($h['recent'] === []): ?>
    <div class="ah-card ah-s" style="text-align:center">अहिलेसम्म टिकट छैन · No tickets yet</div>
  <?php else: foreach ($h['recent'] as $b):
    $ahSeats = trim((string) ($b['seats'] ?? ''));
    $ahSeats = $ahSeats === '' ? '—' : Seats::displayLabels(explode(' ', $ahSeats), 'sleeper', (string) ($b['booking_mode'] ?? 'sharing'), ' ');
    $ahTravel = (string) ($b['travel_date'] ?? ''); ?>
    <a class="ah-t" href="/admin/booking-view.php?pnr=<?= urlencode((string) $b['pnr']) ?>">
      <div class="ah-t-top"><b><?= $e($b['pnr']) ?></b><?= admin_pill((string) $b['status']) ?></div>
      <div class="ah-t-mid"><?= $e(($b['from_city'] ?? '—') . ' → ' . ($b['to_city'] ?? '—')) ?><?= (string) ($b['passenger'] ?? '') !== '' ? ' · ' . $e($b['passenger']) : '' ?></div>
      <div class="ah-t-bot"><span><?= $ahTravel !== '' ? $e(SellerDay::dateLabel($ahTravel)) . ' · ' : '' ?>सिट <?= $e($ahSeats) ?></span><b><?= $e($amountOf($b)) ?></b></div>
    </a>
  <?php endforeach; endif; ?>

  <!-- shortcuts: the pages that already exist -->
  <h2 class="ah-h">छिटो बाटो · Shortcuts</h2>
  <div class="ah-row">
    <a class="ah-btn" href="/admin/bookings.php<?= $q ?>">🎫 <?= $isOwn ? 'मेरा टिकट' : 'टिकट' ?><small><?= $isOwn ? 'My tickets' : 'Tickets' ?></small></a>
    <a class="ah-btn" href="/admin/agent-passengers.php<?= $q ?>">🧑‍🤝‍🧑 <?= $isOwn ? 'मेरा यात्रु' : 'यात्रु' ?><small><?= $isOwn ? 'My passengers' : 'Passengers' ?></small></a>
    <a class="ah-btn" href="/admin/agent-statement.php<?= $q ?>">📜 स्टेटमेन्ट<small>Statement · PDF</small></a>
    <?php if ($isOwn): ?>
      <a class="ah-btn" href="/me/">🪪 मेरो ID कार्ड<small>My ID card</small></a>
    <?php elseif (Auth::can('customers.view')): ?>
      <a class="ah-btn" href="/admin/agent-360.php?agent=<?= $viewId ?>">🗂️ Agent 360<small>limit · KYC · targets</small></a>
    <?php endif; ?>
    <a class="ah-btn" href="/admin/agent-sales.php<?= $q ?>">📊 बिक्री<small>Sales report</small></a>
    <?php if ($isOwn): ?><a class="ah-btn" href="/admin/counter-form.php">🧾 दैनिक हिसाब फारम<small>Daily counter form · print</small></a><?php endif; ?>
    <a class="ah-btn" href="/admin/agent.php<?= $q ?>">💼 पूरा हिसाब<small>Full panel</small></a>
    <?php if ($req !== null): ?>
      <a class="ah-btn" id="ahPayout" href="/admin/agent.php<?= $q === '' ? '?tab=wallet' : $q . '&amp;tab=wallet' ?>#payoutRequest">⏳ भुक्तानी माग <?= $e(inr((float) $req['amount'])) ?><small>Payout requested — waiting</small></a>
    <?php elseif ($isOwn && $comm > 0.009): ?>
      <a class="ah-btn" id="ahPayout" href="/admin/agent.php?tab=wallet#payoutRequest">💸 कमिसन माग्नुहोस्<small>Request payout</small></a>
    <?php endif; ?>
    <?php if ($isOwn && !($canBook && $blocked)): ?>
      <?php if ($waHref !== ''): ?><a class="ah-btn" href="<?= $e($waHref) ?>" target="_blank" rel="noopener">💬 अफिसलाई WhatsApp<small>Help · <?= $e($office['call']) ?></small></a><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<?php if ($ahCount): /* MO-6: the flag 37-motion.js reads on an admin page (no SHG_BOOT here) */ ?>
<script>window.SHG_MOTION = 1; document.documentElement.setAttribute('data-shm-on', '1');</script>
<script defer src="/assets/js/37-motion.js?v=20261226a"></script>
<?php endif; ?>
<?php
admin_footer();
