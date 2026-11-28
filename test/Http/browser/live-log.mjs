// Drives a run's live Log in the command center (spec 2.4, 6.4) in headless Chrome against a real server (php -S, its
// live stream; started by LiveLogBrowserTest, which plays the engine's side on the server's storage when this driver
// asks: its want file):
//   at 1280 px, a running search whose run 1 has 450 lines: its block in the feed shows its newest lines; "Show the full
//   log" opens its Log inline with the newest 400 and "Show earlier lines" (which brings the other 50); new lines join
//   from the stream in order, in the Log and in the block, the feed following the newest while the reader is at the
//   bottom, "Jump to newest" when they are not; a dropped connection loses and doubles nothing; a new run gets its own
//   block, run 1's Log staying open; Copy log copies the server's lines; past 1,000 lines the oldest leave the page and
//   "Show earlier lines" shows; a search planning shows its steps live in the feed;
//   at 1024 and 360 px a new line joins the running block too. Nothing scrolls the page sideways.
// Usage: node live-log.mjs <chrome> <origin> <profileDir> <stepsDir> <desk> <planning> <laptop> <phone> [--shots=<dir>]
import { writeFileSync, existsSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, origin, profile, steps, desk, planning, laptop, phone] = args.filter(a => !a.startsWith('--shots='));
const out = {};
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')`;
async function shot(name) {
  if (!shots) return;
  const r = await send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
async function play(name) {
  writeFileSync(`${steps}/want`, name);
  if (!(await waitFor(() => existsSync(`${steps}/done-${name}`), 'the test to play ' + name, 60000).then(() => true, () => false))) throw new Error('the test did not play ' + name);
}
async function go(id, w, h) {
  await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
  const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
  const nav = await send('Page.navigate', { url: `${origin}/datasets/${id}` });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await load;
  await until(`!!window.sjDetails && !!window.sjCc`);
}
// Run 1's Log: Activity's Full log over the table, opened from run 1's block (activity-log.js).
const box = `document.getElementById('act-log')`;
const lines = `[...(${box} || document.createElement('div')).querySelectorAll('[data-log] > li:not(.lsep):not(.learlier)')]`;
const look = `(() => { const f = document.getElementById('details-pane'), b = ${box}, li = ${lines};
  const keys = li.map(l => l.getAttribute('data-key') + ':' + l.getAttribute('data-seq'));
  return { lines: li.length, unique: new Set(keys).size, last: li.length ? li[li.length - 1].querySelector('.lmsg').textContent.trim() : null,
    earlier: !!(b && b.querySelector('[data-log-earlier]')), atBottom: f.scrollTop + f.clientHeight >= f.scrollHeight - 6,
    jump: !((b && b.querySelector('[data-log-jump]')) || { hidden: true }).hidden, count: ((b && b.querySelector('[data-log-count]')) || {}).textContent || '',
    blocks: [...document.querySelectorAll('#cc-feed .cc-run .cc-run-h b')].map(b => b.textContent),
    blockLines: [...document.querySelectorAll('#cc-feed .cc-run.live [data-cc-lines] li')].map(l => l.textContent),
    page: document.documentElement.scrollWidth - document.documentElement.clientWidth, live: (document.getElementById('wb-conn') || {}).hidden !== false }; })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable');
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });
  // Every EventSource the page opens, to count the ones still open (spec 7.2: one per tab).
  await send('Page.addScriptToEvaluateOnNewDocument', { source: `(() => { const E = window.EventSource; window.__es = [];
    window.EventSource = function (u, o) { const s = new E(u, o); window.__es.push(s); return s; };
    window.EventSource.prototype = E.prototype; Object.assign(window.EventSource, { CONNECTING: 0, OPEN: 1, CLOSED: 2 }); })()` });

  // 1. Run 1's block with its newest lines; its Log opens in Activity with the newest 400; Show earlier lines brings the rest.
  await go(desk, 1280, 860);
  out.block = await js(look);
  await js(`document.querySelector('#cc-feed .cc-run[data-run-n="1"] [data-cc-log]').click()`);
  out.preloaded = await until(`(${look}).lines === 400`);
  out.start = await js(look);
  await js(`${box}.querySelector('[data-log-earlier]').click()`);
  out.earlierLoaded = await until(`(${look}).lines === 450`);
  out.afterEarlier = await js(look);
  await js(`document.getElementById('details-pane').scrollTop = 1e9`);
  // 2. Live lines, in order; the log follows the newest at the bottom.
  await play('d add');
  out.added = await until(`(${look}).last === 'live line two'`, 30000);
  out.afterAdd = await js(look);
  await shot('desktop-live');
  // 3. Scrolled up: Jump to newest; it takes the reader down.
  await js(`document.getElementById('details-pane').scrollTop = 0`);
  await play('d add2');
  out.added2 = await until(`(${look}).last === 'live line three'`, 30000);
  out.scrolledUp = await js(look);
  await js(`(() => { const f = document.getElementById('details-pane'), j = ${box}.querySelector('[data-log-jump]'); f.scrollTop = Math.max(0, f.scrollTop + j.getBoundingClientRect().top - f.getBoundingClientRect().top - 40); })()`);
  await shot('desktop-jump');
  await js(`${box}.querySelector('[data-log-jump]').click()`);
  out.afterJump = await js(look);
  // 4. A dropped connection: the line written meanwhile comes once.
  await send('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
  await until(`!document.getElementById('wb-conn').hidden`, 30000);
  await play('d add3');
  await new Promise(r => setTimeout(r, 1500));
  await send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
  out.reconnected = await until(`(${look}).last === 'live line four'`, 60000);
  out.afterReconnect = await js(look);
  out.streams = await js(`({ made: window.__es.length, open: window.__es.filter(s => s.readyState !== 2).length })`);
  // 5. A new run: its own block, live; run 1's Log stays open on run 1.
  await play('d run2');
  out.run2 = await until(`(${look}).blocks.includes('Run 2') && (${look}).blockLines.includes('run two first line') && (${look}).lines === 454 && ${settled}`, 30000);
  out.afterRun2 = await js(look);
  await shot('desktop-run2');
  // 6. Copy log: the server's lines of run 1.
  const o = new URL(origin).origin;
  await browser.browser.send('Browser.grantPermissions', { origin: o, permissions: ['clipboardReadWrite', 'clipboardSanitizedWrite'] }).catch(() => {});
  out.copied = await js(`(async () => { ${box}.querySelector('[data-log-copy]').click();
    for (let i = 0; i < 60 && !(document.getElementById('sj-toast') && !document.getElementById('sj-toast').hidden); i++) await new Promise(r => setTimeout(r, 50));
    let text = ''; try { text = await navigator.clipboard.readText(); } catch (e) { text = ''; }
    return { lines: text === '' ? 0 : text.split('\\n').length, first: text.split('\\n')[0], hasRun2: text.includes('run two first line') }; })()`);
  // 7. Past 1,000 lines on the page, the oldest leave it.
  await js(`(() => { const key = ${box}.querySelector('.logtab').getAttribute('data-run'); for (let i = 0; i < 1100; i++) document.dispatchEvent(new CustomEvent('sj:activity', { detail: { log: { key, run: 1, seq: 10000 + i, ts: new Date().toISOString(), kind: 'discover.progress', msg: 'synthetic ' + i, credits: 0, err: false } } })); })()`);
  out.capped = await js(look);

  // 8. Planning: its steps live in the feed.
  await go(planning, 1280, 860);
  out.planningAt = await js(`(document.querySelector('#cc-feed [data-cc-planning]') || {}).textContent || null`);
  await play('q plan');
  out.planned = await until(`(document.querySelector('#cc-feed [data-cc-planning]') || {}).textContent === 'Planning · Choosing where to look'`, 30000);
  await shot('desktop-planning');

  // 9. At 1024 and 360 px a new line joins the running block too.
  for (const [name, id, w, h] of [['laptop', laptop, 1024, 768], ['phone', phone, 360, 780]]) {
    await go(id, w, h);
    await until(settled);
    await play(name[0] + ' add');
    out[name] = { added: await until(`(${look}).blockLines.includes('live line two')`, 30000) };
    Object.assign(out[name], await js(look));
    await shot(name + '-live');
  }
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
}
process.stdout.write(JSON.stringify(out) + '\n');
