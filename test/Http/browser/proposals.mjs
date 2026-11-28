// Drives "Suggested for run N" (the engine's proposals, change_cards or strategy_approval) in headless Chrome on a workbook
// page the server rendered with two proposals in its state (ProposalsCardBrowserTest; the answers come from a stand-in
// XMLHttpRequest that records each post and answers with the state's regions as the server would), at 1280, 1024 and
// 360 px: the card lists both, with Apply, Edit, Skip and both for all; Apply on the first posts accept[]=<id> and the
// card shows the other; Skip on that one posts skip[]=<id> and the card leaves. No sideways page scroll.
// Usage: node proposals.mjs <chrome> <fileUrl> <profileDir> [--shots=<dir>]
import { writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, url, profile] = args.filter(a => !a.startsWith('--shots='));
const out = { widths: {} };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')
  && document.getAnimations().every(a => a.playState !== 'running' || a.effect.getComputedTiming().iterations === Infinity)`;
async function shot(name) {
  if (!shots) return;
  await until(settled, 5000);
  const r = await send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
const card = `(() => { const c = document.getElementById('wb-proposals'); return { shown: !!(c && !c.hidden && c.offsetParent),
  items: c ? [...c.querySelectorAll('[data-proposal]')].map(li => li.getAttribute('data-proposal') + ':' + li.querySelector('.pr-l').textContent.trim()) : [],
  all: !!(c && c.querySelector('.pr-all')), page: document.documentElement.scrollWidth - document.documentElement.clientWidth }; })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable');
  for (const [name, w, h] of [['desktop', 1280, 860], ['laptop', 1024, 768], ['phone', 360, 780]]) {
    const o = out.widths[name] = {};
    await send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
    const load = once('Page.loadEventFired', null, 60000, 'the page to load');
    await send('Page.navigate', { url });
    await load;
    await until(`!!window.sjDetails`);
    // A phone opens Details itself (the sheet); from 881 px it is docked and open.
    if (!(await js(`window.sjDetails.isOpen()`))) await js(`window.sjDetails.open('log', document.getElementById('wb-details-btn'))`);
    await until(`window.sjDetails.isOpen()`);
    o.before = await js(card);
    o.buttons = await js(`[...document.querySelectorAll('#wb-proposals [data-proposal]')[0].querySelectorAll('.pr-acts button, .pr-acts a')].map(b => b.textContent.trim())`);
    await shot(`${name}-proposals`);
    await js(`[...document.querySelectorAll('#wb-proposals [data-proposal] button')].find(b => b.textContent.trim() === 'Apply').click()`);
    o.accepted = await until(`window.__sent.filter(s => s.m === 'POST').length === 1 && (${card}).items.length === 1 && ${settled}`);
    o.afterAccept = await js(card);
    await js(`[...document.querySelectorAll('#wb-proposals [data-proposal] button')].find(b => b.textContent.trim() === 'Skip').click()`);
    o.skipped = await until(`window.__sent.filter(s => s.m === 'POST').length === 2 && !(${card}).shown && ${settled}`);
    o.afterSkip = await js(card);
    o.sent = await js(`window.__sent.map(s => s.m + ' ' + s.u + ' ' + decodeURIComponent(s.b))`);
  }
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
}
process.stdout.write(JSON.stringify(out) + '\n');
