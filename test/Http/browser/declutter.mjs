// The workbook area holds what acts on rows or on the workbook itself; what is said about the search and its runs is in
// the command center's feed. For each state of a search (planning, a question, the plan waiting, running, paused,
// waiting for an OK, done, stopped by a limit, failed, nothing found) at 1440 px: every message, notice, strip, card
// and search action visible beside the table (the probe: `stray`), what the feed holds, what the hidden store holds and
// whether any of it shows; the search's title on one line with its tooltip, long, and on a phone.
// Usage: node declutter.mjs <chrome> <origin> <profileDir> <state=id>... [--shots=<dir>]
import { writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, origin, profile, ...sets] = args.filter(a => !a.startsWith('--shots='));
const ids = Object.fromEntries(sets.map(s => s.split('=')));
const out = { states: {}, title: {} };
let b = null;
const until = (expr, ms = 20000) => waitFor(() => b.js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')`;
async function shot(name) {
  if (!shots) return;
  await until(settled, 5000);
  const r = await b.send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
async function go(id, w, h = 900, q = '') {
  await b.send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
  const load = b.once('Page.loadEventFired', null, 60000, 'the workbook to load');
  const nav = await b.send('Page.navigate', { url: `${origin}/datasets/${id}${q}` });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await load;
  await until(`!!window.sjCc && !!window.sjDetails && ${settled}`);
}
// What is visible in the workbook area (.wb-main) that is a message about the search or a search action. The table, its
// header, the cell bar (#wb-fx), the export menu and the views over the table (#cc-filtered, the "Showing rows run N" line) are the workbook's own.
const probe = `(() => {
  const vis = e => !!e && e.getClientRects().length > 0 && getComputedStyle(e).visibility !== 'hidden';
  const main = document.querySelector('.wb-main'), feed = document.getElementById('cc-feed');
  const own = e => e.closest('#wb-fx, #export-menu, #wb-gridbox, #cc-filtered, [data-wb-view], #wb-bulk, .menu, #wb-conn');
  const label = e => (e.id ? '#' + e.id : e.tagName.toLowerCase() + '.' + String(e.className).trim().split(/\\s+/).join('.')) + ': ' + e.textContent.replace(/\\s+/g, ' ').trim().slice(0, 60);
  const sel = '.msg, .strip, .card, .wb-zero, .wb-leave, .ready-card, #wb-ready, [data-cc-adjusted], #wb-relearned, #wb-steering-said, .steps, .wb-state .what, .wb-state .when, #wb-ctl, #wb-strip';
  const stray = [...main.querySelectorAll(sel)].filter(e => vis(e) && !own(e)).map(label);
  const actions = [...main.querySelectorAll('form[action], a[href^="#details"], [data-steer-open]')].filter(e => vis(e) && !own(e) && !e.closest('.wb-tb, .sheets, .qbar') ).map(label);
  const searchForms = [...main.querySelectorAll('form')].filter(f => vis(f) && /\\/(search|notices|adjustments|start-over|assist)\\//.test(f.getAttribute('action') || '')).map(label);
  const kept = document.querySelector('.cc-kept');
  const keptShown = kept ? [...kept.querySelectorAll('*')].filter(vis).map(label) : [];
  const t = document.getElementById('wb-title'), cs = getComputedStyle(t), r = t.getBoundingClientRect();
  const fv = id => { const e = feed.querySelector(id); return !!e && vis(e); };
  const feedText = feed.textContent.replace(/\\s+/g, ' ');
  return { status: (document.getElementById('wb-state') || {}).dataset.status, stray, actions, searchForms, keptShown, keptHolds: kept ? kept.children.length : 0,
    feed: { adjusted: fv('[data-cc-adjusted]'), leads: fv('#wb-leads'), feas: fv('#wb-feas'), leave: fv('#wb-leave'), zero: fv('#wb-zero'), notice: !!document.querySelector('#cc > .msg.err'),
      strip: !!feed.querySelector('#wb-strip .strip'), text: feedText.slice(0, 1500) },
    inMain: { adjusted: vis(main.querySelector('[data-cc-adjusted]')), leads: vis(main.querySelector('#wb-leads')), feas: vis(main.querySelector('#wb-feas')) },
    title: { text: t.textContent.trim(), title: t.getAttribute('title'), ws: cs.whiteSpace, ov: cs.overflow, to: cs.textOverflow, fs: cs.fontSize, fw: cs.fontWeight, h: Math.round(r.height), lh: cs.lineHeight, w: Math.round(r.width), clipped: t.scrollWidth > t.clientWidth + 1 },
    scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth };
})()`;

try {
  b = await launch(chrome, profile);
  await b.send('Page.enable');
  await b.send('Page.addScriptToEvaluateOnNewDocument', { source: "try { localStorage.setItem('sj-onboard-dismissed', '1'); } catch (e) {}" });
  for (const [name, id] of Object.entries(ids)) {
    if (name === 'long') continue;
    await go(id, 1440, 900, name === 'running' ? '?err=steer' : '');
    await until(settled);
    out.states[name] = await b.js(probe);
    await shot(`${name}-1440`);
    if (name === 'running') {
      await b.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 900, deviceScaleFactor: 1, mobile: true });
      await until(settled);
      out.states.running390 = await b.js(probe);
      await shot('running-390-feed');
      await b.js(`document.querySelector('[data-cc-table]').click()`);
      await until(`!!document.querySelector('.cc-table-view')`);
      await shot('running-390-table');
    }
  }
  // The title: long, wide and on a phone.
  for (const w of [1440, 390]) {
    await go(ids.long, w);
    if (w < 600) await b.js(`document.querySelector('[data-cc-table]').click()`);
    await until(`getComputedStyle(document.querySelector('.wb-main')).display !== 'none'`);
    const p = await b.js(probe);
    out.title[w] = p.title;
    await shot(`long-title-${w}`);
  }
  console.log(JSON.stringify(out));
} catch (e) {
  console.log(JSON.stringify({ error: e.message, out }));
} finally {
  if (b) await b.close();
}
