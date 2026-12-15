// node summary.js <label>... - medians of <label>-<n>.json Lighthouse files in the current folder
const fs = require('fs'), med = a => a.sort((x, y) => x - y)[a.length >> 1];
for (const l of process.argv.slice(2)) {
  const R = fs.readdirSync('.').filter(f => f.startsWith(l + '-') && f.endsWith('.json')).map(f => JSON.parse(fs.readFileSync(f))).filter(r => !r.runtimeError);
  if (!R.length) { console.log('RESULT', l, 'no valid run'); continue; }
  const n = k => Math.round(med(R.map(r => r.audits[k].numericValue)));
  const g = k => Math.round(med(R.map(r => (r.audits['mainthread-work-breakdown'].details.items.find(i => i.group === k) || {}).duration || 0)));
  console.log('RESULT', l, 'runs', R.length, 'score', med(R.map(r => Math.round(r.categories.performance.score * 100))), 'LCP', n('largest-contentful-paint'), 'FCP', n('first-contentful-paint'), 'TBT', n('total-blocking-time'), 'TBTs', R.map(r => Math.round(r.audits['total-blocking-time'].numericValue)).join('/'), 'CLS', med(R.map(r => r.audits['cumulative-layout-shift'].numericValue)).toFixed(3), 'SI', n('speed-index'), 'style+layout', g('styleLayout'), 'script', g('scriptEvaluation'), 'bench', Math.round(med(R.map(r => r.environment.benchmarkIndex))));
  for (const t of (R[0].audits['long-tasks']?.details?.items || []).slice(0, 10)) console.log('RESULT   long', l, Math.round(t.startTime), Math.round(t.duration), t.url.split('/').pop().slice(0, 50) || '/');
}
