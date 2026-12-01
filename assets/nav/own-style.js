/* =====================================================================
 *  own-style.js — SHARI NAV's own map style for the site's small maps
 *  (Map Wave 0, #93, 30 Nov 2026).
 *
 *  Used by track.php (assets/js/track-map.js), the trip companion
 *  (assets/js/16-lazy.js), admin/map.php, admin/routes.php "Pick on map"
 *  and the GPS centre (assets/nav/gps-center.js). navigate.html keeps its
 *  own copy of the same logic (prepOwn / registerTiles / navdataBase).
 *
 *    SHGOwnStyle.load(dark)  -> Promise<style | null>
 *        our /navdata day or night style with absolute URLs; vector tiles
 *        through the shgo:// protocol = our tile inside our coverage
 *        (zoom 8-14; when it does not come, nothing else is asked), the
 *        zoomed-out planet tile named in /navdata/meta.json (fallbackTiles,
 *        until our own world map exists - #94) outside it.
 *        The style's always-on 3D extrusion is dropped (flat small maps).
 *        The tile source carries the full credit (OpenMapTiles schema +
 *        OpenStreetMap data, + OpenFreeMap while its planet tile is used).
 *        null = our map server did not answer.
 *    SHGOwnStyle.blank(dark) -> a plain background style: routes, stops and
 *        the bus still draw, the page says why (downText), no outside map
 *        server is asked instead.
 *    SHGOwnStyle.credit      the linked "© OpenMapTiles © OpenStreetMap
 *        contributors" line - pass it as the AttributionControl's
 *        customAttribution so the credit is there on every map, also on the
 *        plain one (MapLibre folds it into the source's longer credit).
 *    SHGOwnStyle.downText    the Nepali + English line for "map did not open".
 *    SHGOwnStyle.satSource() map2 (1 Dec 2026): the raster source for a
 *        small map's Satellite / Hybrid choice (track.php's road map), asked
 *        ONLY by a page whose server said map_satellite_on is 1 (owner: "Keep
 *        satellite"). Esri World Imagery, its credit on the source.
 *    SHGOwnStyle.hybKeep     the source-layers a Hybrid map keeps over the
 *        picture (roads, their names, places, borders, water names) - the
 *        navigator's own list.
 *
 *  The staff domain (*.network) may have no /navdata of its own on the
 *  server (review 30 Nov: there it answered the app's HTML): when the
 *  same-origin meta.json is not JSON, the public site's copy
 *  (https://www.shreehariglobal.in/navdata, needs its CORS header) is read
 *  instead. The deployer's preferred fix is the same nginx block on .network.
 *
 *  MapLibre must be loaded before load() is called (the protocol is
 *  registered on first use). Nothing here is stored on the phone.
 * ===================================================================== */
(function (W) {
  'use strict';
  if (W.SHGOwnStyle) return;
  var PUB = 'https://www.shreehariglobal.in';
  var CREDIT = '<a href="https://openmaptiles.org/" target="_blank" rel="noopener">© OpenMapTiles</a> '
    + '<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap contributors</a>';
  var OFM = '<a href="https://openfreemap.org/" target="_blank" rel="noopener">OpenFreeMap</a>';
  /* owner decision pending - map_satellite_on: the small maps' imagery, asked only by a page whose server said the switch is 1 */
  var SAT_TILES = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';
  var HERE = location.origin, B = '', meta = null, metaP = null, styleP = {}, proto = false;

  /* the /navdata origin in use: B = '' this site, PUB = the public site's copy */
  function base() { return B || HERE; }
  function altOk() { return /\.network$/i.test(String(location.hostname || '')) && HERE !== PUB; }
  function get(u, ms) {
    var ctl = W.AbortController ? new AbortController() : null;
    var tm = setTimeout(function () { if (ctl) ctl.abort(); }, ms || 8000);
    return fetch(u, { credentials: 'same-origin', signal: ctl ? ctl.signal : undefined })
      .then(function (r) { clearTimeout(tm); if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); },
            function (e) { clearTimeout(tm); throw e; });
  }
  function abs(u) { return typeof u === 'string' && u.charAt(0) === '/' && u.charAt(1) !== '/' ? base() + u : u; }
  function tileBox(z, x, y) {
    var n = Math.pow(2, z), R2D = 180 / Math.PI;
    function lat(yy) { var r = Math.PI - 2 * Math.PI * yy / n; return R2D * Math.atan(0.5 * (Math.exp(r) - Math.exp(-r))); }
    return [x / n * 360 - 180, lat(y + 1), (x + 1) / n * 360 - 180, lat(y)];
  }
  function inCoverage(z, x, y) {
    if (z < 8 || !meta) return false;
    var b = tileBox(z, x, y), cov = meta.coverage || [];
    for (var i = 0; i < cov.length; i++) { var c = cov[i]; if (b[0] >= c[0] && b[1] >= c[1] && b[2] <= c[2] && b[3] <= c[3]) return true; }
    return false;
  }
  function grab(url, opts) {
    return fetch(url, opts).then(function (r) { return r.status === 200 ? r.arrayBuffer() : null; }).catch(function () { return null; });
  }
  /* shgo:// - inside our coverage OUR tile only (one that does not come stays empty: no
     public server is asked for it); outside it the zoomed-out planet tile, then ours */
  function register() {
    if (proto) return true;
    if (!W.maplibregl || typeof maplibregl.addProtocol !== 'function') return false;
    proto = true;
    maplibregl.addProtocol('shgo', function (params, ac) {
      var m = /shgo:\/\/(\d+)\/(\d+)\/(\d+)/.exec(params.url), empty = { data: new ArrayBuffer(0) };
      if (!m) return Promise.resolve(empty);
      var z = +m[1], x = +m[2], y = +m[3], fb = (meta && meta.fallbackTiles) || '';
      var own = function () { return grab(base() + '/navdata/tiles/' + z + '/' + x + '/' + y + '.pbf', { credentials: 'same-origin' }); };
      var planet = function () { return fb ? grab(fb.replace('{z}', z).replace('{x}', x).replace('{y}', y), {}) : Promise.resolve(null); };
      var mine = inCoverage(z, x, y);
      return (mine ? own : planet)().then(function (d) { return d || (mine ? null : own()); }).then(function (d) {
        if (ac && ac.signal && ac.signal.aborted) { var e = new Error('aborted'); e.name = 'AbortError'; throw e; }
        return d ? { data: d } : empty;
      });
    });
    return true;
  }
  /* the source's own credit: OpenMapTiles schema + OSM data, + OpenFreeMap while its planet tile is drawn */
  function sourceCredit() { return (meta && meta.fallbackTiles ? OFM + ' ' : '') + CREDIT; }
  function prep(src) {
    var st = JSON.parse(JSON.stringify(src)), viaProto = register();
    st.layers = (st.layers || []).filter(function (l) { return l.type !== 'fill-extrusion'; });
    if (st.glyphs) st.glyphs = abs(st.glyphs);
    if (Array.isArray(st.sprite)) st.sprite.forEach(function (s) { if (s) s.url = abs(s.url); });
    else if (st.sprite) st.sprite = abs(st.sprite);
    Object.keys(st.sources || {}).forEach(function (k) {
      var s = st.sources[k];
      if (!s || s.type !== 'vector') return;
      delete s.url; s.maxzoom = 14;
      s.tiles = viaProto ? ['shgo://{z}/{x}/{y}'] : (s.tiles || []).map(abs);
      s.attribution = sourceCredit();
    });
    return st;
  }
  /* meta.json decides where /navdata lives: this site, else (staff domain only) the public site */
  function loadMeta() {
    if (metaP) return metaP;
    metaP = get('/navdata/meta.json', 6000).then(function (m) { B = ''; return m; }, function (e) {
      if (!altOk()) throw e;
      return get(PUB + '/navdata/meta.json', 6000).then(function (m) { B = PUB; return m; });
    }).then(function (m) { meta = m; return m; }, function () { metaP = null; return null; });
    return metaP;
  }
  function load(dark) {
    var key = dark ? 'night' : 'day', mp = loadMeta();
    if (!styleP[key]) {
      styleP[key] = mp.then(function () { return get(B + '/navdata/style/' + key + '.json', 8000); })
        .then(null, function (e) { styleP[key] = null; throw e; });
    }
    return Promise.all([mp, styleP[key]])
      .then(function (a) { var st = a[1]; return st && st.version === 8 && st.sources && st.layers ? prep(st) : null; })
      .catch(function () { return null; });
  }
  function blank(dark) {
    return { version: 8, name: 'shg-blank', glyphs: base() + '/navdata/fonts/{fontstack}/{range}.pbf', sources: {},
      layers: [{ id: 'background', type: 'background', paint: { 'background-color': dark ? '#0B1426' : '#EEF0F3' } }] };
  }
  function satSource() {
    return { type: 'raster', tiles: [SAT_TILES], tileSize: 256, maxzoom: 18, attribution: 'Imagery © Esri, Maxar, Earthstar Geographics' };
  }
  W.SHGOwnStyle = {
    load: load,
    blank: blank,
    satSource: satSource,
    hybKeep: ['transportation', 'transportation_name', 'place', 'boundary', 'water_name'],
    credit: CREDIT,
    downText: 'नक्सा अहिले खुलेन (हाम्रो नक्सा सर्भर ढिलो छ) - बाटो र बस देखिन्छ · Map did not open (our map server is slow) - the route and bus still show'
  };
})(window);
