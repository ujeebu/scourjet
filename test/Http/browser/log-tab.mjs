// Drives a run's Log in the command center (spec 6.4) in headless Chrome against a real server (php -S, started by
// LogTabBrowserTest, signed in with a session cookie, hosted): at desktop and at phone width the run's block in the feed
// says how it went; "Show the log" opens its Log inline (one request to /details/log?run=), keys and other people's
// addresses hidden, a long answer folded under Show more, Copy log copying the run's lines from the server; Activity
// opens over the table; nothing scrolls the page sideways. With a shots dir it saves Activity and the Log at each width.
// Chrome and the waits: cdp.mjs.
// Usage: node log-tab.mjs <chrome> <workbookUrl> <sessionCookie> <profileDir> [shotsDir]
import { writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const [chrome, url, cookie, profile, shots] = process.argv.slice(2);
const out = { widths: {} };
let browser = null, send, js, once;
// true once expr holds in the page; false when ms pass first (the step's own check then says what it saw).
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
// No htmx request, swap or settle under way, and no finite animation running (the sheet's slide).
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')
  && document.getAnimations().every(a => a.playState !== 'running' || a.effect.getComputedTiming().iterations === Infinity)`;
const after = (expr, ms = 20000) => until(`(${expr}) && ${settled}`, ms);
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
async function shot(name) {
  if (!shots) return;
  await js(`document.activeElement && document.activeElement.blur && document.activeElement.blur()`);   // no focus ring from the driver's own clicks
  const r = await send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
const asked = [];
const logAsks = () => asked.filter(u => /\/details\/log(\?|$)/.test(u)).length;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Network.requestWillBeSent') asked.push(d.params.request.url);
    if (d.method === 'Log.entryAdded' && /Content Security Policy|Content-Security-Policy/i.test(d.params.entry.text || '')) out.cspViolations = [...(out.cspViolations || []), d.params.entry.text];
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable'); await send('Log.enable');
  const origin = new URL(url).origin;
  await send('Network.setCookie', { name: 'sj_session', value: cookie, url: origin, httpOnly: true, sameSite: 'Lax' });
  // The clipboard as a person's browser has it: allowed for the site, the page focused (headless has no window focus).
  await browser.browser.send('Browser.grantPermissions', { origin, permissions: ['clipboardReadWrite', 'clipboardSanitizedWrite'] }).catch(() => {});
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });

  for (const [name, w, h] of [['desktop', 1280, 860], ['phone', 390, 844]]) {
    const o = out.widths[name] = {};
    await size(w, h);
    const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
    asked.length = 0;
    const nav = await send('Page.navigate', { url });
    if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
    await load;
    await js('document.fonts.ready.then(() => true)');
    await until(`!!window.sjCc && ${settled}`);
    o.path = await js('location.pathname');
    o.edition = await js(`document.documentElement.getAttribute('data-edition') || ''`);
    // Nothing of a run's Log before it is asked for: its block in the feed says how the run went.
    o.beforeOpen = { requests: logAsks(), lines: await js(`document.querySelectorAll('#cc-feed [data-log] > li').length`),
      block: await js(`(b => b ? b.querySelector('.cc-run-h').textContent.replace(/\\s+/g, ' ').trim() : null)(document.querySelector('#cc-feed .cc-run'))`) };
    // Activity, over the table (the "⋯" menu).
    await js(`document.querySelector('.cc-more summary').click()`);
    await js(`document.querySelector('.cc-more [data-cmd=activity]').click()`);
    o.activity = await after(`!!document.querySelector('#details-pane #act-lines') && window.sjDetails.isOpen()`);
    o.activityOverTable = await js(`!document.getElementById('cc').contains(document.getElementById('details'))`);
    o.activityRequestsLog = logAsks();
    await shot(name + '-activity');
    await js(`window.sjDetails.close()`);
    // The run's Log, in Activity's Full log over the table: one request.
    asked.length = 0;
    await js(`document.querySelector('#cc-feed .cc-run [data-cc-log]').click()`);
    o.loaded = await after(`!!document.querySelector('#act-log:not([hidden]) [data-log][data-fold]')`);
    o.logRequests = logAsks();
    o.view = await js(`(() => { const f = document.getElementById('details-pane'), log = f.querySelector('#act-log [data-log]'), li = [...log.querySelectorAll(':scope > li[data-seq]')];
      return { lines: li.length, pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        feedOverflow: f.scrollWidth - f.clientWidth, logOverflow: log.scrollWidth - log.clientWidth,
        font: getComputedStyle(log).fontFamily, text: log.innerText }; })()`);
    // The long answer: its start and Show more; open, the formatted JSON, wrapped inside the block.
    const long = `document.querySelector('#act-log [data-log] > li.long')`;
    const state = `(() => { const li = ${long}, b = li.querySelector('[data-log-more]'), pre = li.querySelector('.ljson');
      return { full: !!li.querySelector('.lfull').offsetParent, short: !!li.querySelector('.lshort').offsetParent, more: b.textContent,
        expanded: b.getAttribute('aria-expanded'), json: !!(pre && pre.offsetParent), preOverflow: pre ? pre.scrollWidth - pre.clientWidth : null,
        pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth }; })()`;
    o.folded = await js(state);
    await js(`${long}.querySelector('[data-log-more]').click()`);
    o.opened = await js(state);
    await js(`(() => { const f = document.getElementById('details-pane'), li = ${long}; f.scrollTop = Math.max(0, f.scrollTop + li.getBoundingClientRect().top - f.getBoundingClientRect().top - 60); })()`);
    await shot(name + '-log');
    // Copy log: every line of the run, from the server, said by the toast.
    o.copy = await js(`(async () => { document.querySelector('#act-log [data-log-copy]').click();
      for (let i = 0; i < 40 && !(document.getElementById('sj-toast') && !document.getElementById('sj-toast').hidden); i++) await new Promise(r => setTimeout(r, 50));
      let text = ''; try { text = await navigator.clipboard.readText(); } catch (e) { text = ''; }
      const t = document.getElementById('sj-toast'); return { toast: t && !t.hidden ? t.textContent.trim() : '', lines: text === '' ? 0 : text.split('\\n').length }; })()`);
    await js(`(t => { if (t) t.hidden = true; })(document.getElementById('sj-toast'))`);
  }
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
}
process.stdout.write(JSON.stringify(out) + '\n');
