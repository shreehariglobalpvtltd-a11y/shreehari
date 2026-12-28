<?php
/** route-map.php - the way to the bus on one map: the towns, the yard at Ahmedabad, the road to Nepal (cs2, includes/feedermap.php). Public; the head counts only for signed-in office and counter staff. */
declare(strict_types=1);
define('SHG_APP', true);
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/feedermap.php';
Security::requireRateLimit('route_map', Security::clientIp(), 60, 300);
$e = static fn($v): string => Security::e((string) $v);
$d = FeederMap::data();
$staff = Auth::staffActive();
$date  = Security::isValidDate((string) ($_GET['date'] ?? '')) ? (string) $_GET['date'] : todayISO();
$heads = $staff !== null && Auth::isSellingStaff() && Auth::can('bookings.view') && Auth::bookingScopeAdminId() === null ? FeederMap::heads($date) : null;
$dir   = static fn(float $la, float $ln): string => 'https://www.google.com/maps/dir/?api=1&origin=' . $la . ',' . $ln . '&destination=' . FeederMap::YARD['lat'] . ',' . FeederMap::YARD['lng'] . '&travelmode=driving';
header('Cache-Control: no-store, private');
?><!doctype html>
<html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#0A2A5E"><title>बसको बाटो · S Hari Global</title>
<link rel="stylesheet" href="/assets/vendor/maplibre-gl-4.7.1/maplibre-gl.css">
<style>*{box-sizing:border-box}body{margin:0;background:#EEF2F8;color:#101A2C;font:16px/1.45 Poppins,"Noto Sans Devanagari","Nirmala UI",system-ui,sans-serif}header{background:#0A2A5E;color:#fff;padding:12px 16px;border-bottom:4px solid #DD5F06}header b{font-size:19px}header span{display:block;font-size:14px;opacity:.9}
#map{height:56vh;min-height:320px;background:#dfe7f1}main{max-width:900px;margin:0 auto;padding:12px}.r{display:flex;gap:10px;align-items:center;background:#fff;border:1px solid #D5DCE8;border-radius:14px;padding:11px 13px;margin:0 0 8px}.r i{flex:0 0 14px;height:14px;border-radius:50%}.r b{flex:1}.r small{color:#4A566E}.r a{color:#fff;background:#0A2A5E;border-radius:11px;padding:11px 14px;font-weight:700;text-decoration:none;white-space:nowrap}h2{font-size:17px;margin:16px 0 8px}
.mk{background:#fff;border:2px solid var(--c);border-radius:99px;padding:2px 9px;font:700 13px/1.4 inherit;font-family:inherit;white-space:nowrap;box-shadow:0 2px 6px #0003}.mk.y{background:#DD5F06;color:#fff;border-color:#fff;font-size:15px}.note{color:#4A566E;font-size:14px}</style></head><body>
<header><b>🗺️ बसको बाटो</b><span>तपाईंको ठाउँ → अहमदाबाद → नेपाल</span></header>
<div id="map" role="region" aria-label="Route map"></div><p id="mnote" class="note" style="padding:0 14px" hidden></p>
<main><h2>यी ठाउँबाट अहमदाबाद आएर बस चढ्नुहोस्</h2>
<?php foreach ($d['branches'] as $i => $b): ?><div class="r"><i style="background:hsl(<?= $i * 67 + 200 ?> 70% 42%)"></i><b><?= $e($b['name']) ?> → Ahmedabad<br><small><?= $b['km'] > 0 ? 'करिब ' . (int) round($b['km']) . ' km' : '' ?></small></b><a href="<?= $e($dir($b['lat'], $b['lng'])) ?>" target="_blank" rel="noopener">Google Maps</a></div><?php endforeach; ?>
<?php if ($heads !== null): ?><h2>👥 <?= $e(formatDate($date)) ?> · कहाँबाट कति जना</h2><?php if ($heads === []): ?><p class="note">यो मितिमा अझै यात्रु छैन।</p><?php endif; foreach ($heads as $n => $c): ?><div class="r"><b><?= $e($n) ?></b><b style="flex:0 0 auto"><?= (int) $c ?> जना</b></div><?php endforeach; endif; ?>
</main>
<script src="/assets/vendor/maplibre-gl-4.7.1/maplibre-gl.js"></script><script src="/assets/nav/own-style.js?v=<?= (int) @filemtime(__DIR__ . '/assets/nav/own-style.js') ?>"></script>
<script>
(function () {
  'use strict'; var D = <?= json_encode($d, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, S = window.SHGOwnStyle, note = document.getElementById('mnote');
  if (!window.maplibregl || !S) { note.hidden = false; note.textContent = 'नक्सा खुलेन, तलको Google Maps थिच्नुहोस्।'; return; }
  S.load(false).catch(function () { return null; }).then(function (st) {
    var m; try { m = new maplibregl.Map({ container: 'map', style: st || S.blank(false), center: [76, 25], zoom: 4.6, attributionControl: false, dragRotate: false }); } catch (e) { note.hidden = false; note.textContent = 'यो फोनमा नक्सा खुलेन।'; return; }
    m.addControl(new maplibregl.AttributionControl({ customAttribution: S.credit, compact: true })); m.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');
    if (!st) { note.hidden = false; note.textContent = S.downText || ''; }
    function line(id, c, col, w, dash) { m.addSource(id, { type: 'geojson', data: { type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: c } } }); m.addLayer({ id: id + 'w', type: 'line', source: id, layout: { 'line-cap': 'round', 'line-join': 'round' }, paint: { 'line-color': '#fff', 'line-width': w + 3 } }); m.addLayer({ id: id, type: 'line', source: id, layout: { 'line-cap': 'round', 'line-join': 'round' }, paint: Object.assign({ 'line-color': col, 'line-width': w }, dash ? { 'line-dasharray': [2, 2] } : {}) }); }
    function mark(p, t, c, y) { var e = document.createElement('div'); e.className = 'mk' + (y ? ' y' : ''); e.style.setProperty('--c', c); e.textContent = t; new maplibregl.Marker({ element: e, anchor: 'bottom' }).setLngLat([p.lng, p.lat]).addTo(m); }
    m.on('load', function () {
      line('main', D.main, '#0A2A5E', 5, !D.mainReal); D.branches.forEach(function (b, i) { var c = 'hsl(' + (i * 67 + 200) + ',70%,42%)'; line('b' + i, b.line, c, 4, !b.real); mark(b, b.name, c); });
      D.points.forEach(function (p) { mark(p, p.name, '#0A2A5E'); }); mark(D.yard, '🚌 Ahmedabad', '#DD5F06', true);
      var x = new maplibregl.LngLatBounds(); D.branches.forEach(function (b) { x.extend([b.lng, b.lat]); }); x.extend([72.83, 21.17]).extend([73.61, 24.3]); m.fitBounds(x, { padding: 46, duration: 0 }); document.getElementById('map').dataset.ready = '1';
    });
  });
})();
</script></body></html>
