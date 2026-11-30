/* =====================================================================
 *  own-style.js — SHARI NAV's own map style for the site's small maps
 *  (Map Wave 0, #93, 30 Nov 2026).
 *
 *  Used by track.php (assets/js/track-map.js), the trip companion
 *  (assets/js/16-lazy.js), admin/map.php, admin/routes.php "Pick on map"
 *  and the GPS centre (assets/nav/gps-center.js). navigate.html keeps its
 *  own copy of the same logic (prepOwn / registerTiles).
 *
 *    SHGOwnStyle.load(dark)  -> Promise<style | null>
 *        our /navdata day or night style with absolute URLs; vector tiles
 *        through the shgo:// protocol = our tile inside our coverage
 *        (zoom 8-14), the zoomed-out planet tile named in /navdata/meta.json
 *        (fallbackTiles, until our own world map exists - #94) outside it.
 *        The style's always-on 3D extrusion is dropped (flat small maps).
 *        null = our map server did not answer.
 *    SHGOwnStyle.blank(dark) -> a plain background style: routes, stops and
 *        the bus still draw, the page says why (downText), no outside map
 *        server is asked instead.
 *    SHGOwnStyle.credit      '© OpenStreetMap contributors' - pass it as the
 *        AttributionControl's customAttribution so the credit is there on
 *        every map, also on the plain one.
 *    SHGOwnStyle.downText    the Nepali + English line for "map did not open".
 *
 *  MapLibre must be loaded before load() is called (the protocol is
 *  registered on first use). Nothing here is stored on the phone.
 * ===================================================================== */
(function (W) {
  'use strict';
  if (W.SHGOwnStyle) return;
  var O = location.origin, meta = null, metaP = null, styleP = {}, proto = false;

  function get(u, ms) {
    var ctl = W.AbortController ? new AbortController() : null;
    var tm = setTimeout(function () { if (ctl) ctl.abort(); }, ms || 8000);
    return fetch(u, { credentials: 'same-origin', signal: ctl ? ctl.signal : undefined })
      .then(function (r) { clearTimeout(tm); if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); },
            function (e) { clearTimeout(tm); throw e; });
  }
  function abs(u) { return typeof u === 'string' && u.charAt(0) === '/' && u.charAt(1) !== '/' ? O + u : u; }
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
  /* shgo:// - our tile inside our coverage, the planet tile outside it; each tries the other second */
  function register() {
    if (proto) return true;
    if (!W.maplibregl || typeof maplibregl.addProtocol !== 'function') return false;
    proto = true;
    maplibregl.addProtocol('shgo', function (params, ac) {
      var m = /shgo:\/\/(\d+)\/(\d+)\/(\d+)/.exec(params.url), empty = { data: new ArrayBuffer(0) };
      if (!m) return Promise.resolve(empty);
      var z = +m[1], x = +m[2], y = +m[3], fb = (meta && meta.fallbackTiles) || '';
      var own = function () { return grab(O + '/navdata/tiles/' + z + '/' + x + '/' + y + '.pbf', { credentials: 'same-origin' }); };
      var planet = function () { return fb ? grab(fb.replace('{z}', z).replace('{x}', x).replace('{y}', y), {}) : Promise.resolve(null); };
      var first = inCoverage(z, x, y) ? own : planet, second = first === own ? planet : own;
      return first().then(function (d) { return d || second(); }).then(function (d) {
        if (ac && ac.signal && ac.signal.aborted) { var e = new Error('aborted'); e.name = 'AbortError'; throw e; }
        return d ? { data: d } : empty;
      });
    });
    return true;
  }
  function prep(src) {
    var st = JSON.parse(JSON.stringify(src)), viaProto = register();
    st.layers = (st.layers || []).filter(function (l) { return l.type !== 'fill-extrusion'; });
    st.glyphs = abs(st.glyphs);
    if (Array.isArray(st.sprite)) st.sprite.forEach(function (s) { if (s) s.url = abs(s.url); });
    else st.sprite = abs(st.sprite);
    Object.keys(st.sources || {}).forEach(function (k) {
      var s = st.sources[k];
      if (!s || s.type !== 'vector') return;
      delete s.url; s.maxzoom = 14;
      s.tiles = viaProto ? ['shgo://{z}/{x}/{y}'] : (s.tiles || []).map(abs);
    });
    return st;
  }
  function load(dark) {
    var key = dark ? 'night' : 'day';
    if (!metaP) metaP = get('/navdata/meta.json', 6000).then(function (m) { meta = m; return m; }, function () { metaP = null; return null; });
    if (!styleP[key]) styleP[key] = get('/navdata/style/' + key + '.json', 8000).then(null, function (e) { styleP[key] = null; throw e; });
    return Promise.all([metaP, styleP[key]])
      .then(function (a) { var st = a[1]; return st && st.version === 8 && st.sources && st.layers ? prep(st) : null; })
      .catch(function () { return null; });
  }
  function blank(dark) {
    return { version: 8, name: 'shg-blank', glyphs: O + '/navdata/fonts/{fontstack}/{range}.pbf', sources: {},
      layers: [{ id: 'background', type: 'background', paint: { 'background-color': dark ? '#0B1426' : '#EEF0F3' } }] };
  }
  W.SHGOwnStyle = {
    load: load,
    blank: blank,
    credit: '© OpenStreetMap contributors',
    downText: 'नक्सा अहिले खुलेन (हाम्रो नक्सा सर्भर ढिलो छ) - बाटो र बस देखिन्छ · Map did not open (our map server is slow) - the route and bus still show'
  };
})(window);
