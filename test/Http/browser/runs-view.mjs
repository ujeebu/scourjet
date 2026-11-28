// Opens Details, Runs over the table in headless Chrome against a real server (php -S, started by RunsViewBrowserTest), at
// 1440, 1024, 390 and 360 px, and measures each run's row: whether it overflows, how wide the run's name stays, and whether
// its parts sit on one line (desktop, as before) or its figures go under the name (a phone). Then once more with the
// longest wordings a run's spend has hosted put in the rows' text (SpendCopy's, pinned by RunsViewSpendTest), since this
// server is self-hosted.
// Usage: node runs-view.mjs <chrome> <origin> <profileDir> <datasetId>
import { launch, until as waitFor } from './cdp.mjs';

const [chrome, origin, profile, id] = process.argv.slice(2);
const out = { widths: {} };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')`;
const rows = `(() => { const pane = document.getElementById('details-pane');
  return { pane: pane.scrollWidth - pane.clientWidth, page: document.documentElement.scrollWidth - document.documentElement.clientWidth,
    rows: [...pane.querySelectorAll('.run-group a.pass')].map(a => { const t = a.querySelector('.t').getBoundingClientRect(),
      m = a.querySelector('.time').getBoundingClientRect(), g = a.querySelector('.tag').getBoundingClientRect();
      const mid = r => (r.top + r.bottom) / 2;
      return { text: a.querySelector('.time').textContent, overflow: a.scrollWidth - a.clientWidth, name: Math.round(t.width),
        oneLine: mid(m) > t.top && mid(m) < t.bottom && mid(g) > t.top && mid(g) < t.bottom && m.left >= t.right && g.left >= m.right,
        under: m.top >= t.bottom - 1 && g.top < t.bottom && g.left >= t.right, inside: m.right <= a.getBoundingClientRect().right + 0.5 }; }) }; })()`;
const hosted = ['+12 · 12,345 credits plus AI, not priced yet · 12 min', '+3 · 2,345 credits so far, about $0.56 · 5 min'];

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable');
  for (const [name, w, h] of [['1440', 1440, 900], ['1024', 1024, 768], ['390', 390, 844], ['360', 360, 780]]) {
    await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
    const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
    const nav = await send('Page.navigate', { url: `${origin}/datasets/${id}` });
    if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
    await load;
    await until(`!!window.sjDetails && ${settled}`);
    await js(`window.sjDetails.open('runs')`);
    const o = out.widths[name] = {};
    o.open = await until(`!document.getElementById('details').hidden && document.querySelectorAll('#details-pane .run-group a.pass').length === 2 && ${settled}`);
    o.real = await js(rows);
    await js(`(() => { const t = ${JSON.stringify(hosted)}; document.querySelectorAll('#details-pane .run-group a.pass .time').forEach((m, i) => { m.textContent = t[i]; }); })()`);
    o.hosted = await js(rows);
  }
} catch (e) { out.error = String(e && e.stack || e); }
console.log(JSON.stringify(out));
if (browser) await browser.close();
process.exit(0);
