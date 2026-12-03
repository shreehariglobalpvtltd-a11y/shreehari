/* =====================================================================
 *  nav-g4.js - SHARI NAV, Google-grade pass (map4, 3 Dec 2026)
 *
 *  Owner 3 Dec: every core Google Maps feature, done our own way - our
 *  places shown on our map by default, pins like Google, works with no
 *  signal, smooth GPS, Google-style notification while driving.
 *  (Smooth GPS = the Kalman filter + 10 Hz glide already in navigate.html.)
 *
 *  1 PINS   every place in our map tiles gets a round colour pin by kind
 *           (food orange, stay pink, fuel blue, health red, money teal,
 *           temple brown, shop violet, transit blue ...) from zoom 14 for
 *           the big ones, name beside it - also on the night map, whose
 *           style had no places at all. Tap a pin = the normal place card
 *           (Directions / Start / Save / Share). The style's grey icons
 *           (poi_r1 / poi_r7 / poi_r20 / poi_transit) are hidden instead.
 *  2 OURS   every pinned S Hari pickup / drop point of a running route
 *           (/api/nav-offices.php "stops") as a navy + gold bus pin, from
 *           zoom 5, always on. Offices keep their logo pins (navigate.html).
 *  3 NOTE   driving with the navigator in the background: one silent
 *           sticky notification (tag shg-nav) with the next turn, the
 *           distance and the arrival time; it follows each GPS fix the
 *           phone still delivers, says "arrived", is closed when the page
 *           comes back or the drive ends. Tap = back to the navigator,
 *           "Stop" ends the drive (sw.js notificationclick, nav:1). The
 *           phone's OK is asked once, inside the Start tap.
 *           Honest limit: a phone that stops GPS for a hidden page (most
 *           Android browsers after a while) freezes the text at the last
 *           fix - the notification time shows when that was.
 *  4 AHEAD  while driving, the map tiles of the next ~60 km (zoom 12-14,
 *           ~80 tiles / ~2 MB, our coverage only; refilled every 20 km)
 *           are fetched quietly, 2 at a time, so a
 *           no-signal stretch keeps its map: the service worker keeps them
 *           (TILE_CACHE, capped). Never with Data Saver, offline, preview
 *           2G, or the simulator.
 *
 *  Touches the core only through the page bridge window.SHGNAV_X: hook, S,
 *  at, back, navCfg, openPlace and g4 {lon2x, lat2y, inCoverage, ownTileUrl}.
 * ===================================================================== */
(function () {
  'use strict';
  var X = window.SHGNAV_X;
  if (!X || typeof X.hook !== 'function' || !X.S || !X.g4) return;      /* an older page: nothing changes */
  var S = X.S, hook = X.hook, at = X.at, back = X.back, navCfg = X.navCfg, openPlace = X.openPlace;
  var lon2x = X.g4.lon2x, lat2y = X.g4.lat2y, inCoverage = X.g4.inCoverage, ownTileUrl = X.g4.ownTileUrl;
  function $(sel) { return document.querySelector(sel); }
  var LS = {
    get: function (k, d) { try { var v = localStorage.getItem(k); return v == null ? d : JSON.parse(v); } catch (e) { return d; } },
    set: function (k, v) { try { if (v == null) localStorage.removeItem(k); else localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} }
  };

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
  }
  function L3(ne, hi, en) { return S.lang === 'en' ? en : S.lang === 'hi' ? (hi || ne) : ne; }
  function dark() { return S.styleKey !== 'light' && S.styleKey !== 'sat' && S.styleKey !== 'hyb'; }

  /* ------------------------------------------------------------------
     1 PINS
  ------------------------------------------------------------------ */
  var CATS = [
    { k: 'food', c: '#E8710A', e: '🍽️', ne: 'खाना / होटल-रेस्टुरेन्ट', hi: 'खाना / रेस्टोरेंट', en: 'Restaurant',
      cls: ['restaurant', 'fast_food', 'cafe', 'bar', 'beer', 'pub', 'ice_cream', 'bakery', 'food_court', 'biergarten'] },
    { k: 'stay', c: '#E52592', e: '🏨', ne: 'होटल / लज', hi: 'होटल / लॉज', en: 'Hotel / lodge',
      cls: ['lodging', 'hotel', 'motel', 'guest_house', 'hostel', 'campsite', 'caravan_site'] },
    { k: 'fuel', c: '#1A73E8', e: '⛽', ne: 'पेट्रोल पम्प', hi: 'पेट्रोल पंप', en: 'Fuel', cls: ['fuel', 'charging_station'] },
    { k: 'health', c: '#D93025', e: '🏥', ne: 'अस्पताल / औषधि', hi: 'अस्पताल / दवा', en: 'Hospital / pharmacy',
      cls: ['hospital', 'pharmacy', 'doctors', 'dentist', 'clinic', 'veterinary'] },
    { k: 'money', c: '#00897B', e: '🏧', ne: 'बैंक / ATM', hi: 'बैंक / ATM', en: 'Bank / ATM', cls: ['bank', 'atm', 'bureau_de_change'] },
    { k: 'pray', c: '#A0522D', e: '🛕', ne: 'मन्दिर / धार्मिक स्थल', hi: 'मंदिर / धार्मिक स्थल', en: 'Place of worship',
      cls: ['place_of_worship', 'religion'] },
    { k: 'shop', c: '#8E24AA', e: '🛍️', ne: 'पसल', hi: 'दुकान', en: 'Shop',
      cls: ['shop', 'grocery', 'supermarket', 'convenience', 'clothing_store', 'alcohol_shop', 'mobile_phone', 'hardware', 'marketplace',
            'jewelry', 'florist', 'furniture', 'bicycle', 'car', 'laundry', 'music', 'books', 'gift', 'shoes', 'electronics', 'optician'] },
    { k: 'bus', c: '#1967D2', e: '🚌', ne: 'बस बिसौनी', hi: 'बस स्टॉप', en: 'Bus stop', cls: ['bus'] },
    { k: 'rail', c: '#1967D2', e: '🚆', ne: 'रेल स्टेसन', hi: 'रेलवे स्टेशन', en: 'Railway', cls: ['railway', 'rail'] },
    { k: 'air', c: '#1967D2', e: '✈️', ne: 'विमानस्थल', hi: 'हवाई अड्डा', en: 'Airport', cls: ['airport', 'aerialway'] },
    { k: 'see', c: '#12A4AF', e: '📸', ne: 'घुम्ने ठाउँ', hi: 'घूमने की जगह', en: 'Sight',
      cls: ['attraction', 'museum', 'castle', 'monument', 'viewpoint', 'zoo', 'art_gallery', 'theatre', 'cinema', 'stadium'] },
    { k: 'park', c: '#34A853', e: '🌳', ne: 'पार्क', hi: 'पार्क', en: 'Park', cls: ['park', 'garden', 'playground', 'swimming', 'golf'] },
    { k: 'gov', c: '#5F6368', e: '🏛️', ne: 'सरकारी कार्यालय', hi: 'सरकारी दफ्तर', en: 'Office', cls: ['town_hall', 'post', 'courthouse', 'embassy', 'fire_station'] },
    { k: 'police', c: '#3C4043', e: '🚓', ne: 'प्रहरी', hi: 'पुलिस', en: 'Police', cls: ['police'] },
    { k: 'edu', c: '#795548', e: '🎓', ne: 'स्कूल / कलेज', hi: 'स्कूल / कॉलेज', en: 'School / college', cls: ['school', 'college', 'university', 'library', 'kindergarten'] },
    { k: 'wc', c: '#5F6368', e: '🚻', ne: 'शौचालय', hi: 'शौचालय', en: 'Toilets', cls: ['toilets'] },
    { k: 'park2', c: '#1A73E8', e: '🅿️', ne: 'पार्किङ', hi: 'पार्किंग', en: 'Parking', cls: ['parking'] }
  ];
  var OTHER = { k: 'other', c: '#70757A', e: '📍', ne: 'ठाउँ', hi: 'जगह', en: 'Place', cls: [] };
  /* who wins a crowded street, like Google Maps: food, stays, fuel and health first; shops last */
  var PRIO = { food: 0, stay: 0, fuel: 0, health: 0, bus: 1, rail: 1, air: 1, money: 1, pray: 1, police: 1,
               see: 2, park: 2, gov: 2, edu: 3, wc: 3, park2: 3, shop: 4, other: 5 };
  var BY_CLS = {};
  CATS.forEach(function (c) { c.cls.forEach(function (x) { BY_CLS[x] = c; }); });
  /* g4c: our tiles file most restaurants, banks, pharmacies, temples, police, toilets, parking under
     class "amenity" (and bakeries under "shop") with the real kind in "subclass" - those were grey
     "other" pins. The kind key is the subclass for these broad classes, the class otherwise. */
  var BROAD = ['amenity', 'shop', 'tourism', 'leisure', 'historic', 'office', 'craft'];
  var SHOP = CATS.filter(function (c) { return c.k === 'shop'; })[0];
  function keyOf(props) {
    var c = props['class'];
    return BROAD.indexOf(c) !== -1 ? (props.subclass || c) : c;
  }
  function catOf(props) {                                                /* the same key the pin picture uses */
    var c = BY_CLS[keyOf(props)];
    return c || (props['class'] === 'shop' ? SHOP : OTHER);
  }
  var KEY = ['match', ['get', 'class'], BROAD, ['coalesce', ['get', 'subclass'], ['get', 'class']], ['get', 'class']];

  /* the class -> pin name expression, and the label colour (a darker / lighter shade of the pin) */
  function matchExpr(val) {
    var e = ['match', KEY];
    CATS.forEach(function (c) { e.push(c.cls, val(c)); });
    e.push(['match', ['get', 'class'], 'shop', val(SHOP), val(OTHER)]);
    return e;
  }
  function shade(hex, f) {
    var n = parseInt(hex.slice(1), 16), r = n >> 16, g = (n >> 8) & 255, b = n & 255;
    function m(v) { return Math.max(0, Math.min(255, Math.round(f < 0 ? v * (1 + f) : v + (255 - v) * f))); }
    return '#' + ((1 << 24) + (m(r) << 16) + (m(g) << 8) + m(b)).toString(16).slice(1);
  }

  /* a round pin: colour disc, white ring, soft shadow, the emoji in the middle (drawn at 2x) */
  function drawPin(color, emoji, ring) {
    var R = 2, s = 26 * R, cv = document.createElement('canvas');
    cv.width = cv.height = s;
    var x = cv.getContext('2d');
    if (!x) return null;
    x.shadowColor = 'rgba(0,0,0,.35)'; x.shadowBlur = 2.5 * R; x.shadowOffsetY = 1 * R;
    x.beginPath(); x.arc(s / 2, s / 2, s / 2 - 3 * R, 0, Math.PI * 2); x.fillStyle = color; x.fill();
    x.shadowColor = 'transparent';
    x.lineWidth = 1.8 * R; x.strokeStyle = ring || '#FFFFFF'; x.stroke();
    x.font = (12 * R) + 'px "Noto Color Emoji","Apple Color Emoji","Segoe UI Emoji",sans-serif';
    x.textAlign = 'center'; x.textBaseline = 'middle';
    x.fillText(emoji, s / 2, s / 2 + 0.8 * R);
    try { return { width: s, height: s, data: new Uint8Array(x.getImageData(0, 0, s, s).data.buffer) }; } catch (e) { return null; }
  }
  var IMG = {};
  function addImages(m) {
    CATS.concat([OTHER]).forEach(function (c) {
      var id = 'g4-' + c.k;
      if (m.hasImage(id)) return;
      var im = IMG[id] || (IMG[id] = drawPin(c.c, c.e));
      if (im) try { m.addImage(id, im, { pixelRatio: 2 }); } catch (e) {}
    });
    if (!m.hasImage('g4-ours')) {
      var o = IMG.ours || (IMG.ours = drawPin('#0B2A5B', '🚌', '#E2B33C'));
      if (o) try { m.addImage('g4-ours', o, { pixelRatio: 2 }); } catch (e) {}
    }
  }

  var NAME = ['coalesce', ['get', 'name:latin'], ['get', 'name:en'], ['get', 'name_int'], ['get', 'name']];
  var POI_IDS = ['g4-poi-1', 'g4-poi-2', 'g4-poi-3'];
  var OLD_POI = ['poi_r1', 'poi_r7', 'poi_r20', 'poi_transit'];
  /* the class list of every kind whose priority is within [p0, p1] */
  function clsIn(p0, p1) {
    var out = [];
    CATS.forEach(function (c) { if (PRIO[c.k] >= p0 && PRIO[c.k] <= p1) out = out.concat(c.cls); });
    return out;
  }
  function poiLayer(id, minz, textZ, rank) {
    var dk = dark();
    return {
      id: id, type: 'symbol', source: 'openmaptiles', 'source-layer': 'poi', minzoom: minz,
      filter: ['all', ['match', ['geometry-type'], ['Point', 'MultiPoint'], true, false], rank],
      layout: {
        'icon-image': matchExpr(function (c) { return 'g4-' + c.k; }),
        'icon-size': ['interpolate', ['linear'], ['zoom'], 14, 0.78, 17, 1],
        'symbol-sort-key': ['+', matchExpr(function (c) { return PRIO[c.k] * 1000; }), ['coalesce', ['get', 'rank'], 500]],
        'text-field': ['step', ['zoom'], '', textZ, NAME],
        'text-font': ['Noto Sans Regular'],
        'text-size': ['interpolate', ['linear'], ['zoom'], 15, 11, 18, 13],
        'text-max-width': 8,
        'text-variable-anchor': ['left', 'right', 'top'],
        'text-radial-offset': 1.05,
        'text-justify': 'auto',
        'text-optional': true
      },
      paint: {
        'text-color': matchExpr(function (c) { return dk ? shade(c.c, 0.45) : shade(c.c, -0.25); }),
        'text-halo-color': dk ? 'rgba(11,20,38,.9)' : '#FFFFFF',
        'text-halo-width': 1.3
      }
    };
  }
  function firstLabel(m) {
    var ls = (m.getStyle().layers || []);
    for (var i = 0; i < ls.length; i++) if (/^place_/.test(ls[i].id)) return ls[i].id;
    return undefined;
  }
  function addPins() {
    var m = S.map;
    if (!m || !m.getSource('openmaptiles')) return;          /* satellite only: no place data */
    addImages(m);
    OLD_POI.forEach(function (id) { if (m.getLayer(id)) try { m.setLayoutProperty(id, 'visibility', 'none'); } catch (e) {} });
    var before = firstLabel(m);
    /* by kind, not by the tile's rank (which puts shops above restaurants): 1 = food, stays, fuel,
       health, transit, money, temples, police from zoom 14; 2 = sights, parks, offices, schools,
       toilets, parking from 15.5; 3 = shops and the rest from 16.5. Added 3, 2, 1: the layer added
       last is drawn on top and placed first, so the kinds that matter on a journey win the space. */
    var top = clsIn(0, 1), mid = clsIn(2, 3);
    [poiLayer(POI_IDS[2], 16.5, 17, ['!', ['match', KEY, top.concat(mid), true, false]]),
     poiLayer(POI_IDS[1], 15.5, 16, ['match', KEY, mid, true, false]),
     poiLayer(POI_IDS[0], 14, 15, ['match', KEY, top, true, false])
    ].forEach(function (l) {
      if (m.getLayer(l.id)) return;
      try { if (before) m.addLayer(l, before); else m.addLayer(l); } catch (e) {}
    });
    drawOurs();
  }

  /* ------------------------------------------------------------------
     2 OURS - S Hari pickup / drop points
  ------------------------------------------------------------------ */
  var OURS = null;
  function oursData() {
    return { type: 'FeatureCollection', features: (OURS || []).map(function (s, i) {
      return { type: 'Feature', geometry: { type: 'Point', coordinates: [+s.lng, +s.lat] },
               properties: { i: i, name: String(s.name || '') } };
    }) };
  }
  function drawOurs() {
    var m = S.map;
    if (!m || !OURS || !OURS.length) return;
    addImages(m);
    var src = m.getSource('g4-ours');
    if (src) src.setData(oursData());
    else try { m.addSource('g4-ours', { type: 'geojson', data: oursData() }); } catch (e) { return; }
    if (m.getLayer('g4-ours')) return;
    var dk = dark();
    try {
      m.addLayer({
        id: 'g4-ours', type: 'symbol', source: 'g4-ours', minzoom: 5,
        layout: {
          'icon-image': 'g4-ours', 'icon-allow-overlap': true, 'icon-size': ['interpolate', ['linear'], ['zoom'], 5, 0.7, 12, 1.1],
          'text-field': ['step', ['zoom'], '', 9, ['get', 'name']], 'text-font': ['Noto Sans Bold'], 'text-size': 12,
          'text-anchor': 'top', 'text-offset': [0, 1.1], 'text-max-width': 9, 'text-optional': true
        },
        paint: { 'text-color': dk ? '#F5D77A' : '#0B2A5B', 'text-halo-color': dk ? 'rgba(11,20,38,.9)' : '#FFFFFF', 'text-halo-width': 1.5 }
      });
    } catch (e) {}
  }
  function loadOurs() {
    if (typeof navCfg !== 'function') return;
    navCfg().then(function (j) {
      OURS = (j && Array.isArray(j.stops)) ? j.stops.filter(function (s) { return isFinite(+s.lat) && isFinite(+s.lng); }) : [];
      drawOurs();
    }).catch(function () {});
  }
  function oursPlace(s) {
    var kind = s.kind === 'both' ? L3('चढ्ने + झर्ने ठाउँ', 'चढ़ने + उतरने की जगह', 'Pickup + drop point')
      : s.kind === 'drop' ? L3('झर्ने ठाउँ', 'उतरने की जगह', 'Drop point') : L3('चढ्ने ठाउँ', 'चढ़ने की जगह', 'Pickup point');
    return { name: 'S Hari Global · ' + s.name, sub: [kind, s.landmark, (s.routes || []).join(', ')].filter(Boolean).join(' · '),
             lat: +s.lat, lng: +s.lng, kind: 'stop', ours: true };
  }

  /* tap a pin (ours first, then the biggest place under the finger) = the place card */
  function onClick(e) {
    var m = S.map;
    if (!m || S.level === 'nav' || S.level === 'dir' || S.level === 'pick') return;
    var box = [[e.point.x - 10, e.point.y - 10], [e.point.x + 10, e.point.y + 10]];
    var ids = ['g4-ours'].concat(POI_IDS).filter(function (id) { return m.getLayer(id); });
    if (!ids.length) return;
    var fs; try { fs = m.queryRenderedFeatures(box, { layers: ids }); } catch (er) { return; }
    if (!fs || !fs.length) return;
    var f = fs[0], g = f.geometry && f.geometry.coordinates, p;
    if (f.layer.id === 'g4-ours') {
      var s = OURS && OURS[f.properties.i];
      if (!s) return;
      p = oursPlace(s);
    } else {
      if (!g || g.length < 2) return;
      var pr = f.properties || {}, c = catOf(pr), lbl = L3(c.ne, c.hi, c.en);
      var nm = pr['name:latin'] || pr['name:en'] || pr.name_int || pr.name || lbl;
      var loc = pr['name:nonlatin'] && pr['name:nonlatin'] !== nm ? pr['name:nonlatin'] : '';
      var sc = pr.subclass && pr.subclass !== pr['class'] ? String(pr.subclass).replace(/_/g, ' ') : '';
      p = { name: String(nm), local: loc, sub: [c.e + ' ' + lbl, sc].filter(Boolean).join(' · '), lat: +g[1], lng: +g[0], kind: 'poi', cat: c.k };
    }
    if (typeof openPlace === 'function') openPlace(p, S.level === 'place');
  }
  /* 3D buildings (the navigator's 'b3d', added on top of everything) hid the pins and the names on
     the 3D map: keep them under the first label layer, as Google Maps draws them */
  var B3D_T = 0;
  function keepB3d() {
    if (B3D_T) return;
    B3D_T = requestAnimationFrame(function () {
      B3D_T = 0;
      var m = S.map;
      try {
        if (!m || !m.getLayer('b3d') || typeof m.getLayersOrder !== 'function') return;
        /* the first label AFTER the last road line: buildings stay over the roads (3D), under the names */
        var ord = m.getLayersOrder(), ib = ord.indexOf('b3d'), first = -1, lastRoad = -1, i, l;
        for (i = 0; i < ord.length; i++) {
          l = m.getLayer(ord[i]);
          if (l && l.type === 'line' && l.sourceLayer === 'transportation') lastRoad = i;
        }
        for (i = lastRoad + 1; i < ord.length; i++) { l = m.getLayer(ord[i]); if (l && l.type === 'symbol') { first = i; break; } }
        if (first >= 0 && ib > first) m.moveLayer('b3d', ord[first]);
      } catch (e) {}
    });
  }
  var CLICK_ON = false;
  function bindClicks() {
    var m = S.map;
    if (!m || CLICK_ON) return;
    CLICK_ON = true;
    m.on('click', onClick);
    m.on('styledata', keepB3d);
    keepB3d();
    /* a computer mouse: the hand over a pin, like Google Maps */
    if (window.matchMedia && matchMedia('(hover: hover)').matches) {
      var t = 0;
      m.on('mousemove', function (e) {
        var now = Date.now(); if (now - t < 80) return; t = now;
        var ids = ['g4-ours'].concat(POI_IDS).filter(function (id) { return m.getLayer(id); });
        var hit = false;
        try { hit = ids.length && m.queryRenderedFeatures(e.point, { layers: ids }).length > 0; } catch (er) {}
        var cv = m.getCanvas();
        if (hit) { cv.style.cursor = 'pointer'; cv.dataset.g4 = '1'; }
        else if (cv.dataset.g4) { cv.style.cursor = ''; delete cv.dataset.g4; }
      });
    }
  }

  hook('styleLoad', addPins);
  var READY = false;
  function ready() { if (READY) return; READY = true; bindClicks(); addPins(); loadOurs(); }
  hook('mapReady', ready);
  /* this file is deferred: the map may already be up when it runs */
  try { if (S.map && S.map.isStyleLoaded && S.map.isStyleLoaded()) ready(); } catch (e) {}

  /* ------------------------------------------------------------------
     3 NOTE - the driving notification
  ------------------------------------------------------------------ */
  var NOTE = { last: '', at: 0, on: false };
  function swReg() {
    try { return 'serviceWorker' in navigator ? navigator.serviceWorker.getRegistration() : Promise.resolve(null); }
    catch (e) { return Promise.resolve(null); }
  }
  function noteOk() { return 'Notification' in window && Notification.permission === 'granted'; }
  function live(N) { return N && !N.preview && !N.sim && S.nav === N; }
  function txt(id) { var el = $('#' + id); return el ? String(el.textContent || '').trim() : ''; }
  function noteShow(N, final) {
    if (!noteOk() || !live(N)) return;
    var title, body;
    if (N.arrived) {
      title = '🏁 ' + L3('पुग्नुभयो', 'पहुँच गए', 'You have arrived');
      body = txt('banTxt');
    } else {
      title = [txt('banDist'), txt('banTxt')].filter(Boolean).join(' · ');
      body = [txt('nbTime'), txt('nbSub')].filter(Boolean).join(' · ');
    }
    if (!title) return;
    var key = title + '|' + body, now = Date.now();
    if (!final && (key === NOTE.last || now - NOTE.at < 1500)) return;
    NOTE.last = key; NOTE.at = now;
    swReg().then(function (reg) {
      if (!reg || typeof reg.showNotification !== 'function') return;
      return reg.showNotification(title, {
        body: body, tag: 'shg-nav', renotify: !!final, silent: !final, requireInteraction: !final,
        icon: '/assets/img/icon-192.png', badge: '/assets/img/badge-96.png', timestamp: now, lang: S.lang || 'ne',
        data: { url: '/navigate.html', nav: 1 },
        actions: final ? [] : [{ action: 'navstop', title: L3('यात्रा रोक्नुहोस्', 'यात्रा रोकें', 'Stop') }]
      });
    }).then(function () { NOTE.on = true; }).catch(function () {});
  }
  function noteClose() {
    if (!NOTE.on) return;
    NOTE.on = false; NOTE.last = ''; NOTE.at = 0;
    swReg().then(function (reg) { return reg && reg.getNotifications ? reg.getNotifications({ tag: 'shg-nav' }) : []; })
      .then(function (l) { (l || []).forEach(function (n) { try { n.close(); } catch (e) {} }); }).catch(function () {});
  }
  function askOnce() {
    if (!('Notification' in window) || Notification.permission !== 'default' || LS.get('shg:g4:nask', null)) return;
    LS.set('shg:g4:nask', Date.now());
    try { var r = Notification.requestPermission(); if (r && r.catch) r.catch(function () {}); } catch (e) {}
  }
  document.addEventListener('visibilitychange', function () {
    var N = S.nav;
    if (document.visibilityState === 'hidden') { if (live(N) && !N.arrived) noteShow(N, false); }
    else noteClose();
  });
  try {
    if ('serviceWorker' in navigator) navigator.serviceWorker.addEventListener('message', function (ev) {
      var d = ev && ev.data;
      if (!d || d.type !== 'shg-nav-stop') return;
      noteClose();
      if (S.level === 'nav' && typeof back === 'function') back();
    });
  } catch (e) {}

  /* ------------------------------------------------------------------
     4 AHEAD - the next ~60 km of map, fetched quietly while driving
  ------------------------------------------------------------------ */
  var AHEAD_M = 60000, REFILL_M = 20000, MAX_BATCH = 400;
  var AH = { N: null, upto: -1, busy: false };
  function aheadTiles(L, a0, a1) {
    var seen = {}, out = [];
    for (var z = 12; z <= 14; z++) {
      /* zoom 14 (what the driving camera draws) and 13: the tiles the line runs through; zoom 12
         (the zoomed-out look) one tile around it - ~80 tiles, ~2 MB per 60 km */
      var stepM = 40075016 * Math.cos(25 * Math.PI / 180) / Math.pow(2, z) / 2, pad = z === 12 ? 1 : 0;
      for (var a = a0; a <= a1 + stepM; a += stepM) {
        var pt = at(L, Math.min(a, L.len)).p, x = lon2x(pt[0], z), y = lat2y(pt[1], z);
        for (var dx = -pad; dx <= pad; dx++) for (var dy = -pad; dy <= pad; dy++) {
          var k = z + '/' + (x + dx) + '/' + (y + dy);
          if (seen[k] || !inCoverage(z, x + dx, y + dy)) continue;
          seen[k] = 1; out.push([z, x + dx, y + dy]);
          if (out.length >= MAX_BATCH) return out;
        }
      }
    }
    return out;
  }
  function aheadTick(N) {
    if (!live(N) || AH.N !== N || AH.busy || N.arrived) return;
    if (!S.own || navigator.onLine === false) return;
    var c = navigator.connection; if (c && (c.saveData || /2g/.test(c.effectiveType || ''))) return;
    var L = N.route && N.route.L; if (!L || !L.len) return;
    if (AH.upto >= 0 && N.along < AH.upto - (AHEAD_M - REFILL_M)) return;   /* 40+ km of map still ahead */
    var a0 = Math.max(N.along || 0, AH.upto), a1 = Math.min(L.len, (N.along || 0) + AHEAD_M);
    if (a1 <= a0) return;
    var list;
    try { list = aheadTiles(L, a0, a1); } catch (e) { return; }
    AH.upto = a1; AH.busy = true;
    var i = 0;
    function worker() {
      if (i >= list.length || AH.N !== N || S.nav !== N) return Promise.resolve();
      var t = list[i++];
      return fetch(ownTileUrl(t[0], t[1], t[2]), { credentials: 'same-origin' })
        .then(function (r) { return r && r.ok ? r.arrayBuffer() : null; }, function () { return null; })
        .then(worker);
    }
    Promise.all([worker(), worker()]).then(function () { AH.busy = false; }, function () { AH.busy = false; });
  }

  hook('navStart', function (N) {
    if (!N || N.preview || N.sim) return;
    NOTE.last = ''; NOTE.at = 0;
    askOnce();
    AH = { N: N, upto: -1, busy: false };
    setTimeout(function () { aheadTick(N); }, 4000);              /* after the route's own tiles */
  });
  hook('navFix', function (f, N) {
    if (document.visibilityState === 'hidden') noteShow(N, false);
    aheadTick(N);
  });
  hook('arrive', function (N) {
    if (document.visibilityState === 'hidden') noteShow(N, true); else noteClose();
  });
  hook('navStop', function () { noteClose(); AH = { N: null, upto: -1, busy: false }; });

  /* ------------------------------------------------------------------
     5 OFFLINE FIND (g4b) - our search server cannot be reached (no
     signal, server down): "Food / Hotels / Petrol ..." and a typed name
     are answered from the map already on this phone - the places in the
     tiles the map holds now, our own pickup points, and town names.
     Nothing is sent anywhere. navigate.html asks it only after its own
     search failed.
  ------------------------------------------------------------------ */
  var QCLS = {
    petrol: ['fuel'], fuel: ['fuel'], restaurant: CATS[0].cls, food: CATS[0].cls, dhaba: CATS[0].cls, hotel: CATS[1].cls,
    atm: ['atm', 'bank'], bank: ['bank', 'atm'], hospital: ['hospital', 'doctors', 'clinic', 'dentist'], pharmacy: ['pharmacy'],
    'bus stand': ['bus'], temple: ['place_of_worship'], police: ['police'], parking: ['parking'], toilet: ['toilets']
  };
  function dist(a, b) {
    var k = Math.cos((a[1] + b[1]) / 2 * Math.PI / 180), dx = (a[0] - b[0]) * k, dy = a[1] - b[1];
    return Math.sqrt(dx * dx + dy * dy) * 111320;
  }
  function findLocal(q, ref) {
    var m = S.map;
    q = String(q || '').trim().toLowerCase();
    if (!m || q.length < 2) return [];
    var cls = QCLS[q] || null, out = [], seen = {};
    function add(name, local, sub, ll, kind, e) {
      if (!name || !ll || !isFinite(ll[0]) || !isFinite(ll[1])) return;
      var k = name.toLowerCase() + '|' + ll[0].toFixed(3) + '|' + ll[1].toFixed(3);
      if (seen[k]) return;
      seen[k] = 1;
      out.push({ name: name, local: local || '', sub: sub, lng: +ll[0], lat: +ll[1], kind: kind, e: e, m: ref ? dist(ref, ll) : 0 });
    }
    function hit(s) { return s && String(s).toLowerCase().indexOf(q) !== -1; }
    var fs = [];
    try { fs = m.querySourceFeatures('openmaptiles', { sourceLayer: 'poi' }); } catch (e) {}
    fs.forEach(function (f) {
      var p = f.properties || {}, g = f.geometry && f.geometry.type === 'Point' ? f.geometry.coordinates : null;
      if (!g) return;
      var nm = p['name:latin'] || p['name:en'] || p.name_int || p.name, loc = p['name:nonlatin'] && p['name:nonlatin'] !== nm ? p['name:nonlatin'] : '';
      if (cls ? cls.indexOf(keyOf(p)) === -1 : !(hit(nm) || hit(loc) || hit(p.name))) return;
      var c = catOf(p);
      add(String(nm || L3(c.ne, c.hi, c.en)), loc, c.e + ' ' + L3(c.ne, c.hi, c.en), g, 'poi', c.e);
    });
    if (!cls) {
      (OURS || []).forEach(function (s) { if (hit(s.name) || hit(s.landmark)) { var o = oursPlace(s); add(o.name, '', o.sub, [o.lng, o.lat], 'stop', '🚌'); } });
      var pl = [];
      try { pl = m.querySourceFeatures('openmaptiles', { sourceLayer: 'place' }); } catch (e) {}
      pl.forEach(function (f) {
        var p = f.properties || {}, g = f.geometry && f.geometry.type === 'Point' ? f.geometry.coordinates : null;
        var nm = p['name:latin'] || p['name:en'] || p.name;
        if (g && (hit(nm) || hit(p.name))) add(String(nm), p['name:nonlatin'] || '', String(p['class'] || 'place'), g, 'place', '📍');
      });
    }
    if (ref) out = out.filter(function (x) { return x.m < 60000; });
    out.sort(function (a, b) { return a.m - b.m; });
    return out.slice(0, 15);
  }
  /* ------------------------------------------------------------------
     6 PLACE DETAILS (g4c) - a tapped shop / hotel / restaurant shows its
     phone (Call), website and opening hours with "Open now / Closed", like
     Google Maps. From our own server (api/nav-place-info.php, built from
     OpenStreetMap). Only the PLACE's spot is sent, never the person's.
  ------------------------------------------------------------------ */
  var INFO = {};
  function hm(m) { m = m % 1440; return ('0' + Math.floor(m / 60)).slice(-2) + ':' + ('0' + (m % 60)).slice(-2); }
  /* the common opening_hours forms: "24/7", "08:00-20:00", "Mo-Fr 09:00-17:00; Sa 10:00-14:00; Su off",
     "Mo,We 10:00-13:00,15:00-19:00", "18:00-02:00". Anything else -> null (the raw text is still shown). */
  function hoursNow(s, now) {
    s = String(s || '').trim().toLowerCase();
    if (!s) return null;
    if (s === '24/7') return { open: true, allDay: true };
    var D = ['mo', 'tu', 'we', 'th', 'fr', 'sa', 'su'], plan = {}, any = false;
    var rules = s.split(';');
    for (var i = 0; i < rules.length; i++) {
      var r = rules[i].trim().replace(/\bph\s*,\s*/g, '').replace(/\s*,\s*ph\b/g, '');   /* "Mo-Su,PH 09:00-21:00" */
      if (!r) continue;
      if (/^(ph|sh)\b/.test(r)) continue;                       /* public / school holidays: not today's answer */
      var m = r.match(/^((?:(?:mo|tu|we|th|fr|sa|su)(?:\s*-\s*(?:mo|tu|we|th|fr|sa|su))?\s*,?\s*)+)?(.*)$/);
      var days = [], rest = (m[2] || '').trim();
      if (m[1]) {
        m[1].split(',').forEach(function (part) {
          var q = part.trim().split(/\s*-\s*/), a = D.indexOf(q[0]), b = q[1] ? D.indexOf(q[1]) : a;
          if (a < 0 || b < 0) return;
          for (var k = a; ; k = (k + 1) % 7) { days.push(k); if (k === b) break; }
        });
      } else days = [0, 1, 2, 3, 4, 5, 6];
      var spans = [];
      if (rest === 'off' || rest === 'closed') spans = [];
      else if (rest === '24/7' || rest === '') { if (rest === '') return null; spans = [[0, 1440]]; }
      else {
        var parts = rest.split(',');
        for (var j = 0; j < parts.length; j++) {
          var t = parts[j].trim().match(/^(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})\+?$/);
          if (!t) return null;
          spans.push([+t[1] * 60 + +t[2], +t[3] * 60 + +t[4]]);
        }
      }
      days.forEach(function (d) { plan[d] = spans; });
      any = true;
    }
    if (!any) return null;
    var day = (now.getDay() + 6) % 7, min = now.getHours() * 60 + now.getMinutes(), y = (day + 6) % 7, nxt = null;
    var today = plan[day] || [], yest = plan[y] || [];
    for (var a = 0; a < yest.length; a++) {
      if (yest[a][1] < yest[a][0] && min < yest[a][1]) return { open: true, until: hm(yest[a][1]) };
    }
    for (var b = 0; b < today.length; b++) {
      var o = today[b][0], c = today[b][1];
      if (c <= o) { if (min >= o) return { open: true, until: hm(c) }; }
      else if (min >= o && min < c) return c >= 1440 && o === 0 ? { open: true, allDay: true } : { open: true, until: hm(c) };
      if (o > min && (nxt === null || o < nxt)) nxt = o;
    }
    return { open: false, opens: nxt === null ? '' : hm(nxt) };
  }
  /* "Open now · closes 22:30" (green) / "Closed now · opens 09:00" (red) / null when the text is unusual */
  function statusLine(x) {
    var st = x.hours ? hoursNow(x.hours, new Date()) : null;
    if (!st) return '';
    if (st.allDay) return '<b style="color:#188038">' + esc(L3('२४ घण्टा खुला', '24 घंटे खुला', 'Open 24 hours')) + '</b>';
    if (st.open) return '<b style="color:#188038">' + esc(L3('अहिले खुला', 'अभी खुला', 'Open now')) + '</b> · ' + esc(L3('बन्द हुने', 'बंद होगा', 'closes')) + ' ' + st.until;
    return '<b style="color:#D93025">' + esc(L3('अहिले बन्द', 'अभी बंद', 'Closed now')) + '</b>' + (st.opens ? ' · ' + esc(L3('खुल्ने', 'खुलेगा', 'opens')) + ' ' + st.opens : '');
  }
  /* the buttons that go in the card's first row, next to Directions (seen without opening the card) */
  function infoButtons(x) {
    var h = '';
    if (x.phone) h += '<a class="btn ghost g4-call" href="tel:' + esc(x.phone) + '">📞 ' + esc(L3('फोन', 'कॉल', 'Call')) + '</a>';
    if (x.website) h += '<a class="btn ghost g4-web" href="' + esc(x.website) + '" target="_blank" rel="noopener noreferrer">🌐 ' + esc(L3('वेबसाइट', 'वेबसाइट', 'Website')) + '</a>';
    return h;
  }
  /* the full details further down the card */
  function infoHtml(x) {
    var h = '';
    if (x.phone) h += '<div class="note g4-row">📞 <a href="tel:' + esc(x.phone) + '"><b>' + esc(x.phone) + '</b></a></div>';
    if (x.website) h += '<div class="note g4-row">🌐 <a href="' + esc(x.website) + '" target="_blank" rel="noopener noreferrer">' +
      esc(x.website.replace(/^https?:\/\/(www\.)?/i, '').replace(/\/$/, '').slice(0, 60)) + '</a></div>';
    if (x.hours) { var line = statusLine(x); h += '<div class="note g4-row">🕒 ' + (line ? line + '<br>' : '') + '<span style="opacity:.75">' + esc(x.hours) + '</span></div>'; }
    return h ? '<div class="g4-info">' + h + '<div class="note" style="opacity:.6;font-size:11px">© OpenStreetMap</div></div>' : '';
  }
  var PEND = {};
  function placeInfo(p) {
    if (!p || p.ours || !p.name || !isFinite(p.lat) || !isFinite(p.lng) || p.me) return;
    var key = String(p.name).toLowerCase() + '|' + (+p.lat).toFixed(4) + '|' + (+p.lng).toFixed(4);
    function put(x) {
      var t = S.to, body = $('#sheetBody'), box = $('#placeX');  /* the card may be a copy of p: compare the place */
      if (!x || !t || S.level !== 'place' || t.name !== p.name || Math.abs(t.lat - p.lat) > 1e-6 || Math.abs(t.lng - p.lng) > 1e-6) return;
      if (!body || !box || body.querySelector('.g4-info, .g4-status')) return;
      var line = statusLine(x), btn = infoButtons(x), row = body.querySelector('.acts'), at = body.querySelector('.place-l') || body.querySelector('.place-s');
      if (line && at) at.insertAdjacentHTML('afterend', '<div class="place-l g4-status">🕒 ' + line + '</div>');
      var dir = row && row.querySelector('#pDir');                /* Call right after Directions, like Google */
      if (btn && row) (dir || row).insertAdjacentHTML(dir ? 'afterend' : 'beforeend', btn);
      var h = infoHtml(x);
      if (h) box.insertAdjacentHTML('afterbegin', h);
    }
    if (key in INFO) { put(INFO[key]); return; }
    if (navigator.onLine === false) return;
    if (PEND[key]) { PEND[key].then(put); return; }       /* the card re-draws: one question per place */
    var url = '/api/nav-place-info.php?lat=' + (+p.lat).toFixed(6) + '&lng=' + (+p.lng).toFixed(6) + '&name=' + encodeURIComponent(String(p.name).slice(0, 150));
    PEND[key] = fetch(url, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { delete PEND[key]; if (!j || !j.ok) return null; INFO[key] = j.info || null; return INFO[key]; })
      .catch(function () { delete PEND[key]; return null; });
    PEND[key].then(put);
  }
  hook('placeCard', placeInfo);

  function offlineWord() { return L3('📴 अफलाइन: यो फोनको नक्साबाट', '📴 ऑफ़लाइन: इस फ़ोन के नक्शे से', '📴 Offline: from the map on this phone'); }

  /* for tests and the console */
  window.SHGNavG4 = { cats: CATS, catOf: catOf, keyOf: keyOf, hoursNow: hoursNow, aheadTiles: aheadTiles, ours: function () { return OURS; },
                      findLocal: findLocal, offlineWord: offlineWord };
})();
