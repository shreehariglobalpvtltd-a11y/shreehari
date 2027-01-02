<?php
/**
 * =====================================================================
 *  bus-live.php?s=SID&r=p|c&e=EXP&k=SIG - "बस कहाँ पुग्यो" for ONE bus, its whole journey (tl1, 27 Dec 2026).
 *
 *  The link the counter sends on WhatsApp (includes/buslink.php). r=p for the passenger's family: the bus only.
 *  r=c for the driver and the helper: also this bus's own passengers. No sign-in; a wrong, run-out or replaced link gets one
 *  neutral page that does not say which.
 *
 *  First paint = the JSON below + assets/js/bus-live.js (which asks api/bus-live.php again every 15 s while the page is looked
 *  at). The map is the site's own (assets/js/track-map.js), loaded on a tap or when the phone is idle - never before the words.
 *  Works with no GPS at all: then the timetable speaks, and says that it is the timetable.
 * =====================================================================
 */
declare(strict_types=1);
define('SHG_APP', true);
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/buslink.php';

header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');       // the address holds the key: no other site may read it

$e    = static fn(mixed $v): string => Security::e((string) $v);
$ver  = static fn(string $f): int => (int) @filemtime(__DIR__ . $f);
$link = BusLink::check($_GET);
if (!Security::rateLimit($link !== null ? 'bus_live_page' : 'bus_live_bad', Security::clientIp(), $link !== null ? 120 : 30, 60)) {
    http_response_code(429);
    exit('एकछिन पर्खनुहोस् · Please wait a minute.');
}
$paused = $link !== null && BusLink::paused($link);
$data = $link !== null ? BusLink::data($link) : null;
$crew = $data !== null && $link['role'] === 'c';
if ($data === null) {
    http_response_code($paused ? 503 : 404);
}
$w     = $data['where'] ?? null;
$q     = $link !== null ? 's=' . $link['sid'] . '&r=' . $link['role'] . '&e=' . $link['exp'] . '&k=' . rawurlencode((string) $_GET['k']) : '';
$phone = preg_replace('/[^\d+]/', '', Settings::officePhone()) ?? '';
$title = $crew ? 'बसको यात्रु र बाटो' : 'बस कहाँ पुग्यो';
?><!doctype html>
<html lang="ne">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="referrer" content="no-referrer">
<meta name="theme-color" content="#12264E">
<meta name="format-detection" content="telephone=no">
<title><?= $e($title) ?> · S Hari Global</title>
<link rel="icon" href="/assets/img/favicon-32.png">
<script>(function(){try{var d=document.documentElement,t=(localStorage.getItem('shg:theme')||'').replace(/"/g,'');if(t!=='light'&&t!=='dark'&&t!=='amoled')t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';d.setAttribute('data-theme',t==='light'?'light':'dark')}catch(e){}})();</script>
<link rel="stylesheet" href="/assets/css/bus-live.css?v=<?= $ver('/assets/css/bus-live.css') ?>">
</head>
<body>
<?php if ($data === null): ?>
<main class="wrap"><section class="card gone">
<?php if ($paused): ?>
  <div class="gi" aria-hidden="true">⏸️</div>
  <h1>लाइभ ठाउँ अहिले बन्द गरिएको छ</h1>
  <p>Live tracking is paused.</p>
  <p>बसको बारेमा कार्यालयमा फोन गर्नुहोस् · Please call the office about your bus.</p>
<?php else: ?>
  <div class="gi" aria-hidden="true">🔗</div>
  <h1>यो लिङ्क चल्दैन वा सकिसक्यो</h1>
  <p>This link does not work or has ended.</p>
  <p>नयाँ लिङ्क काउन्टरबाट माग्नुहोस् · Ask the counter for a new link.</p>
<?php endif; ?>
  <?php if ($phone !== ''): ?><a class="btn" href="tel:<?= $e($phone) ?>">📞 कार्यालय · Office</a><?php endif; ?>
</section></main>
<?php else: ?>
<header class="top"><div class="in">
  <div><b><?= $e($w['route']) ?></b><span><?= $e(date('j M Y', (int) strtotime($w['date']))) ?> · <?= $e($w['dep']) ?></span></div>
  <?php if ($w['bus'] !== ''): ?><strong class="plate"><?= $e($w['bus']) ?></strong><?php endif; ?>
</div></header>
<main class="wrap" id="blMain">
  <p class="net" id="blNet" role="status" hidden></p>
  <section class="hero" id="blHero" aria-live="polite">
    <span class="tag" id="blTag"></span>
    <h1 id="blPlace"><?= $e($title) ?></h1>
    <p id="blSub"></p>
    <div class="nxt" id="blNext" hidden></div>
    <p class="meta" id="blMeta"></p>
  </section>
<?php if ($crew): ?>
  <section class="card send" id="blSend">
    <p id="sdSay" role="status" aria-live="polite"><b>यात्रा सुरु गर्दा यो थिच्नुहोस्</b>यात्रु र कार्यालयले बस कहाँ पुग्यो हेर्न पाउँछन् · Press when you start</p>
    <button type="button" class="btn go big" id="sdOn">📍 यात्रा सुरु · Start and share</button>
    <button type="button" class="btn ghost" id="sdOff" hidden>✋ पठाउन बन्द गर्ने · Stop</button>
    <p class="note" id="sdTip" hidden>🔆 यो पाना खुला र फोन चार्जमा राख्नुहोस्। Screen बन्द हुँदा ठाउँ पठाउन रोकिन्छ, फेरि खोल्दा आफैं सुरु हुन्छ · Keep this page open and the phone on charge.</p>
  </section>
  <a class="btn go" id="blNav" target="_blank" rel="noopener" hidden></a>
  <section class="card" id="blCrew">
    <h2>यात्रु · Passengers</h2>
    <div class="tot" id="blTot"></div>
    <div class="chips" id="blChips" role="group" aria-label="चढ्ने ठाउँ · Pickup"></div>
    <div class="bus" id="blBus"></div>
    <div class="list" id="blList"></div>
    <p class="note">यो लिङ्क चालक र सहायकका लागि मात्र हो, अरूलाई नपठाउनुहोस् · For the crew only, do not forward.</p>
  </section>
<?php endif; ?>
  <section class="card" id="mapCard">
    <h2>नक्सा · Map</h2>
    <button type="button" class="btn ghost" id="mapBtn">🗺️ नक्सामा हेर्नुहोस् · Show on the map</button>
    <p class="note hidden" id="mapSub"></p>
  </section>
  <section class="card">
    <h2>बाटो · The journey</h2>
    <ol class="rail" id="blRail"></ol>
    <p class="note">सबै समय भारतको हो, नेपालमा 15 मिनेट थप्नुहोस् · Times are India time, add 15 minutes for Nepal.</p>
  </section>
  <?php if (!$crew && $phone !== ''): ?><a class="btn ghost" href="tel:<?= $e($phone) ?>">📞 कार्यालय · Office</a><?php endif; ?>
</main>
<noscript><p class="wrap">यो पेज हेर्न JavaScript चाहिन्छ · This page needs JavaScript.</p></noscript>
<script>window.SHG_BUS=<?= Security::jsonForHtml(['q' => $q, 'crew' => $crew, 'd' => $data, 'map' => ['js' => '/assets/js/track-map.js?v=' . $ver('/assets/js/track-map.js'), 'css' => '/assets/css/track-map.css?v=' . $ver('/assets/css/track-map.css'), 'style' => '/assets/nav/own-style.js?v=' . $ver('/assets/nav/own-style.js')]]) ?>;</script>
<script src="/assets/js/bus-live.js?v=<?= $ver('/assets/js/bus-live.js') ?>"></script>
<?php endif; ?>
</body>
</html>
