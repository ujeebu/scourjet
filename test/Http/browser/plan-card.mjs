// Drives the plan card (spec 6.1) in the command center's feed (spec 6.4) in headless Chrome against a real server
// (php -S with test/Support/steer-test-router.php, started by PlanCardBrowserTest), at 1280, 1024 and 360 px, each width
// on its own search waiting on its plan and its own search waiting with a question:
//   1. the page opens with the card in the feed, editable, Proceed in view at its foot; no sheet over the table;
//   2. How many: the pencil opens the line's editor in place, Save changes it, the line says Changed, the card's cost
//      comes back with it; Esc closes an editor and gives focus back to its pencil;
//   3. a source removed with its cross; a column added from the Columns editor;
//   4. Advanced setup opens Setup over the table; closed, Plan brings the card back into view; Proceed starts run 1:
//      the card leaves the feed for the run's block, the status says "Run 1 · running";
//   5. a search waiting with a question opens on it, its options as buttons, Proceed off with the reason said.
// After every step nothing scrolls the page sideways, nor the feed. With a shots dir it saves the steps' screenshots.
// Usage: node plan-card.mjs <chrome> <origin> <profileDir> <readyId,questionId>... [--shots=<dir>]
import { writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, origin, profile, ...pairs] = args.filter(a => !a.startsWith('--shots='));
const out = { widths: {} };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')
  && document.getAnimations().every(a => a.playState !== 'running' || a.effect.getComputedTiming().iterations === Infinity)`;
const after = (expr, ms = 20000) => until(`(${expr}) && ${settled}`, ms);
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
async function shot(name) {
  if (!shots) return;
  await until(settled, 5000);
  const r = await send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
async function go(id) {
  const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
  const nav = await send('Page.navigate', { url: `${origin}/datasets/${id}` });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await load;
  await js('document.fonts.ready.then(() => true)');
  await until(`!!window.sjDetails && !!window.sjCc`);   // the page's scripts (deferred) have run
}
const text = s => `(e => e ? e.textContent.replace(/\\s+/g, ' ').trim() : null)(document.querySelector(${JSON.stringify(s)}))`;
// Proceed closes the card where it ends and scrolls with it (operator, 2026-11-23: no sticky buttons in the command center):
// not sticky, and in view once the feed is scrolled to it.
const fits = `(() => { const p = document.getElementById('cc-feed'), go = document.querySelector('#plan-card .pc-go'), b = go && go.querySelector('.btn.primary');
  const bar = go && go.closest('.pc-sticky'), keep = p.scrollTop;
  if (b) b.scrollIntoView({ block: 'nearest' });
  const r = b ? b.getBoundingClientRect() : null, pr = p.getBoundingClientRect();
  const out = { page: document.documentElement.scrollWidth - document.documentElement.clientWidth, feed: p.scrollWidth - p.clientWidth,
    proceedInView: !!r && r.top >= pr.top - 1 && r.bottom <= pr.bottom + 1 && r.bottom <= innerHeight + 1 && r.right <= innerWidth + 1,
    sticky: !!bar && getComputedStyle(bar).position === 'sticky' };
  p.scrollTop = keep; return out; })()`;
// The words of a line of the card (its editor left out).
const line = key => `(() => { const dd = document.querySelector('#pc-${key} dd'); if (!dd) return null; const c = dd.cloneNode(true);
  c.querySelectorAll('.pc-ed, details, form, .pc-pen').forEach(e => e.remove()); return c.textContent.replace(/\\s+/g, ' ').trim(); })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable');
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });

  const widths = [['desktop', 1280, 860], ['laptop', 1024, 768], ['phone', 360, 780]];
  for (let i = 0; i < widths.length; i++) {
    const [name, w, h] = widths[i];
    const [ready, question] = pairs[i].split(',');
    const o = out.widths[name] = {};
    await size(w, h);

    // 1. The page opens on the card, in the feed.
    await go(ready);
    o.opened = await after(`!!window.sjCc && !!document.querySelector('#cc-feed .cc-plan #plan-card[data-editable]')`);
    o.sheet = await js(`window.sjDetails.isOpen()`);
    o.who = await js(text('#cc-feed .cc-plan .cc-who'));
    o.title = await js(text('#pc-title'));
    o.lines = await js(`({ row: ${line('row')}, columns: ${line('columns')}, where: ${line('where')}, rows: ${line('rows')}, sources: document.querySelectorAll('#pc-sources dd > .pc-list > li').length })`);
    o.primaries = await js(`document.querySelectorAll('.btn.primary:not([hidden])').length`);
    o.fits1 = await js(fits);
    await shot(`${name}-1-card`);

    // 2. How many, in place.
    await js(`document.querySelector('#pc-rows [data-pc-edit]').click()`);
    o.rowsEditor = await js(`(() => { const ed = document.getElementById('pc-rows-f'); return { shown: !ed.hidden, focused: document.activeElement === ed.querySelector('input[name=rows]'),
      expanded: document.querySelector('#pc-rows [data-pc-edit]').getAttribute('aria-expanded') }; })()`);
    await js(`(() => { const i = document.querySelector('#pc-rows-f input[name=rows]'); i.value = '50'; i.form.querySelector('button[type=submit]').click(); })()`);
    o.rowsSaved = await after(`(${line('rows')}) === 'Up to 50 rows'`);
    o.rowsChanged = await js(`(() => { const l = document.getElementById('pc-rows'); return { changed: l.classList.contains('changed'), tag: (l.querySelector('.pc-tag') || {}).textContent || null,
      said: (document.querySelector('#plan-card .msg.ok') || {}).textContent || null }; })()`);
    o.costLine = await js(line('cost'));
    o.fits2 = await js(fits);
    await shot(`${name}-2-edited`);
    // Esc closes an editor, focus back on its pencil; the sheet stays open.
    await js(`document.querySelector('#pc-where [data-pc-edit]').click()`);
    await js(`document.activeElement.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))`);
    o.esc = await js(`({ closed: document.getElementById('pc-where-f').hidden, focusOnPen: document.activeElement === document.querySelector('#pc-where [data-pc-edit]'),
      ccOpen: !document.getElementById('workbook').classList.contains('cc-folded') })`);

    // 3. A source removed; a column added.
    const before = await js(`document.querySelectorAll('#pc-sources .pc-list li').length`);
    await js(`document.querySelector('#pc-sources .pc-list li .chip-x').click()`);
    o.sourceRemoved = await after(`document.querySelectorAll('#pc-sources .pc-list li').length === ${before - 1}`);
    await js(`document.querySelector('#pc-columns [data-pc-edit]').click()`);
    await js(`(() => { const i = document.getElementById('pc-col-new'); i.value = 'Email'; i.form.querySelector('button[type=submit]').click(); })()`);
    o.columnAdded = await after(`/Email/.test(${line('columns')} || '')`);
    o.fits3 = await js(fits);
    await shot(`${name}-3-columns`);

    // 4. Advanced setup over the table; closed, Plan brings the card back into view; Proceed.
    await js(`document.querySelector('#plan-card .pc-adv').click()`);
    o.setup = await after(`window.sjDetails.isOpen() && document.querySelector('#details [role=tab][aria-selected=true]')?.getAttribute('data-tab') === 'setup' && !!document.querySelector('#details-pane .setup')`);
    o.setupOverTable = await js(`!document.getElementById('cc').contains(document.getElementById('details'))`);
    await shot(`${name}-4-setup`);
    await js(`document.querySelector('[data-details-close]').click()`);
    await after(`!window.sjDetails.isOpen()`);
    await js(`document.getElementById('cc-feed').scrollTop = 0; window.sjDetails.open('plan')`);
    o.back = await after(`!window.sjDetails.isOpen() && document.activeElement === document.getElementById('pc-title')`);
    o.backInView = await js(`(() => { const t = document.getElementById('pc-title').getBoundingClientRect(), f = document.getElementById('cc-feed').getBoundingClientRect();
      return t.top >= f.top - 1 && t.bottom <= f.bottom + 1; })()`);
    await js(`document.querySelector('#plan-card .pc-go .btn.primary').click()`);
    // Running with no rows on the page yet, the page loads again (workbook.js: the grid comes with the rows): every read
    // below allows for a document between two loads.
    const runningNow = `!!window.sjCc && (e => !!e && e.getAttribute('data-status') === 'running')(document.getElementById('wb-state'))
      && !document.querySelector('#cc-feed #plan-card') && !!document.querySelector('#cc-feed .cc-run')`;
    o.proceeded = await after(runningNow, 30000);
    await new Promise(r => setTimeout(r, 1500));   // the reload, if it comes, has come
    o.proceeded = o.proceeded && await after(runningNow, 30000);
    o.afterProceed = await js(`({ pill: ${text('#cc-pill')}, run: ${text('#cc-feed .cc-run .cc-run-h b')}, ready: document.getElementById('wb-ready').hidden,
      primaries: document.querySelectorAll('#cc .btn.primary').length,
      cmds: [...document.querySelectorAll('#wb-chips [data-cmd]')].map(b => b.textContent.trim()) })`);
    await shot(`${name}-5-proceeded`);

    // 5. A question first.
    await go(question);
    o.qOpened = await after(`!!document.querySelector('#cc-feed #plan-card [data-pc-questions]') && !window.sjDetails.isOpen()`);
    o.qWho = await js(text('#cc-feed .cc-plan .cc-who'));
    o.qPill = await js(text('#cc-pill'));
    o.question = await js(`(() => { const c = document.querySelector('#plan-card [data-pc-continue]');
      return { text: document.querySelector('#plan-card .pc-qq legend b').textContent.trim(),
        options: [...document.querySelectorAll('#plan-card .pc-q-opts .pc-opt:not(.pc-own) > span[dir]')].map(b => b.textContent.trim()),
        best: document.querySelector('#plan-card .pc-best').textContent, proceed: !!document.querySelector('#plan-card .pc-go'),
        continueDisabled: c.disabled, guesses: document.querySelector('#plan-card [data-pc-guesses]').textContent.trim() }; })()`);
    o.fits5 = await js(`({ page: document.documentElement.scrollWidth - document.documentElement.clientWidth, feed: (p => p.scrollWidth - p.clientWidth)(document.getElementById('cc-feed')) })`);
    await shot(`${name}-6-question`);
  }
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
}
process.stdout.write(JSON.stringify(out) + '\n');
