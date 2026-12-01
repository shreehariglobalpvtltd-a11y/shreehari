/* wc1-motion-harness.js - runs assets/js/37-motion.js in a tiny fake browser (Node, no packages).
   Called by tests/wc1-motion-test.php; prints one JSON line of results. Not served to anyone. */
'use strict';
var fs = require('fs'), vm = require('vm'), path = require('path');
var SRC = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', '37-motion.js'), 'utf8');

function classList() {
  var set = {};
  return {
    add: function (c) { set[c] = 1; }, remove: function (c) { delete set[c]; },
    contains: function (c) { return !!set[c]; },
    toggle: function (c, on) { if (on === undefined) on = !set[c]; if (on) set[c] = 1; else delete set[c]; return on; },
    list: function () { return Object.keys(set).sort(); }
  };
}
function el(attrs, text) {
  var a = attrs || {};
  return { classList: classList(), children: [], textContent: text || '', style: { setProperty: function () {} },
    getAttribute: function (k) { return Object.prototype.hasOwnProperty.call(a, k) ? a[k] : null; },
    setAttribute: function (k, v) { a[k] = String(v); }, _a: a };
}
function run(opts) {
  var listeners = [], vib = [], raf = [], ios = [];
  var html = el(opts.htmlAttrs || {}), body = el(opts.bodyAttrs || {});
  var counted = opts.countEls || [];
  var doc = {
    documentElement: html, body: body, hidden: false,
    addEventListener: function (t) { listeners.push(t); },
    getElementById: function () { return null; },
    querySelectorAll: function (s) { return s === '[data-shm-count]' ? counted : (s === '.view.active' && opts.views ? opts.views : []); },
    createElement: function () { return el(); }
  };
  if (opts.vt) doc.startViewTransition = function (cb) { cb(); return { finished: Promise.resolve(), skipTransition: function () {} }; };
  var nav = { vibrate: function (p) { vib.push(p); return true; }, connection: { saveData: !!opts.saveData } };
  var win = {
    navigator: nav, document: doc, location: { hash: opts.hash || '#/' },
    matchMedia: function () { return { matches: !!opts.reduced }; },
    MutationObserver: function () { this.observe = function () {}; },
    IntersectionObserver: function (cb) { this.observe = function (t) { ios.push([cb, t]); }; this.unobserve = function () {}; },
    requestAnimationFrame: function (f) { raf.push(f); return raf.length; },
    Date: Date, Math: Math, Promise: Promise, setTimeout: function () {}, parseFloat: parseFloat, isFinite: isFinite, String: String
  };
  if (opts.boot) win.SHG_BOOT = { settings: opts.boot };
  if (opts.flag) win.SHG_MOTION = opts.flag;
  win.window = win;
  var ctx = vm.createContext(win);
  ctx.navigator = nav; ctx.document = doc; ctx.location = win.location;
  vm.runInContext(SRC, ctx);
  /* fire the IntersectionObservers, then run animation frames at 0, 300, 700 ms */
  ios.forEach(function (x) { x[0]([{ isIntersecting: true, target: x[1] }]); });
  var ts = [0, 300, 700, 900], frames = [];
  for (var i = 0; i < ts.length && raf.length; i++) {
    var q = raf.splice(0); q.forEach(function (f) { f(ts[i]); });
    frames.push(counted.map(function (c) { return c.textContent; }));
  }
  var out = { api: !!win.SHGMotion, route: !!(win.SHGMotion && win.SHGMotion.route), classes: html.classList.list(),
    listeners: listeners.sort(), frames: frames, finals: counted.map(function (c) { return c.textContent; }) };
  if (opts.views && win.SHGMotion && win.SHGMotion.route) {
    /* MO-3: a hash change runs the router inside the glide; the new view's own entry must end there */
    var ran = 0; win.location.hash = '#/results';
    win.SHGMotion.route(function () { ran++; });
    out.routeRan = ran; out.vtDuring = html.classList.contains('shm-vt');
  }
  if (opts.buzz) {
    win.navigator.vibrate(12); win.navigator.vibrate([10, 34, 16]); win.navigator.vibrate(8);
    out.vibAfterBurst = vib.slice(); win.navigator.vibrate(0); out.vibStop = vib.slice();
    out.wrapped = win.navigator.vibrate !== undefined && !!win.navigator.vibrate._shm;
  }
  return out;
}
var R = {};
R.off = run({ boot: { motion_v2_on: false, motion_vt_on: '0', motion_lite_on: 0 } });
R.offAdmin = run({ countEls: [el({ 'data-shm-count': '1250', 'data-shm-prefix': '₹' }, '₹1,250')] });
R.v2vt = run({ boot: { motion_v2_on: true, motion_vt_on: '1' }, vt: true });
var anims = { css: 0, tr: 0 };
var view = el({}); view.getAnimations = function () {
  return [{ animationName: 'shgSnapIn', finish: function () { anims.css++; } }, { finish: function () { anims.tr++; } }];
};
R.glide = run({ boot: { motion_v2_on: true, motion_vt_on: true }, vt: true, views: [view] });
R.glide.finishedCss = anims.css; R.glide.finishedOther = anims.tr;
R.v2noApi = run({ boot: { motion_v2_on: '1', motion_vt_on: '1' } });
R.liteLow = run({ boot: { motion_lite_on: true }, htmlAttrs: { 'data-tier': 'low' } });
R.liteHighReduced = run({ boot: { motion_lite_on: true }, htmlAttrs: { 'data-tier': 'high' }, reduced: true });
R.liteHigh = run({ boot: { motion_lite_on: true }, htmlAttrs: { 'data-tier': 'high' } });
R.buzz = run({ boot: { motion_haptic_one_on: true }, buzz: true });
R.countAdmin = run({ bodyAttrs: { 'data-shm-on': '1' }, countEls: [el({ 'data-shm-count': '1250', 'data-shm-prefix': '₹' }, '₹1,250'), el({ 'data-shm-count': '-500', 'data-shm-prefix': '₹' }, '-₹500')] });
R.countReduced = run({ flag: { count: 1 }, reduced: true, countEls: [el({ 'data-shm-count': '1250' }, '₹1,250')] });
R.countZero = run({ bodyAttrs: { 'data-shm-on': '0' }, countEls: [el({ 'data-shm-count': '1250' }, '₹1,250')] });
process.stdout.write(JSON.stringify(R));
