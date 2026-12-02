// Drives the command center (spec 6.4, option A) in headless Chrome against a real server (php -S with
// test/Support/steer-test-router.php, started by CommandCenterBrowserTest), at 1440, 1280, 1024, 390 and 360 px, each
// width on its own searches: one waiting with a question before its first run, one running (run 1 done, run 2 going),
// one done.
//   1. the frame: fixed on the left, 400 px, full height, its top line (back, name, status, menu, fold); the feed; the
//      buttons for the state; the prompt; the hint. On a phone it is the main screen with "Table · N".
//   2. before the first run: the request, the question and the plan card in the feed; Advanced setup and Cancel;
//   3. running: Run 1's block (done, rows, credits), Run 2's block with its newest lines, live; "Show the log" opens
//      Run 1's Log inline; Pause, Stop, Plan, Columns, Sources; Plan and Columns open over the table, never in the frame;
//      the frame stays put while the page scrolls; folded, a rail, and still folded after a reload;
//   4. done: Find more, Export, Plan, Columns, Sources; a change in words: "Saved as a note. It affects which rows are kept, not where
//      the search looks." with its chip, the prompt cleared; "/pause": why not; over the limit: the limit's line, the words kept;
//   5. axe (no violation) and no sideways scroll at every width.
// Usage: node cc.mjs <chrome> <origin> <profileDir> <stepsDir> <axePath> <question:running:done>... [--shots=<dir>]
import { writeFileSync, existsSync, readFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, origin, profile, steps, axePath, ...sets] = args.filter(a => !a.startsWith('--shots='));
const axeSource = readFileSync(axePath, 'utf8');
const out = { widths: {} };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')`;
const after = (expr, ms = 20000) => until(`(${expr}) && ${settled}`, ms);
async function shot(name) {
  if (!shots) return;
  await until(settled, 5000);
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
  await until(`!!window.sjCc && !!window.sjDetails && ${settled}`);
}
const codes = { Enter: 13, Escape: 27 };
async function key(k) {
  const base = { key: k, code: k, windowsVirtualKeyCode: codes[k] };
  await send('Input.dispatchKeyEvent', k === 'Enter' ? { type: 'keyDown', text: '\r', unmodifiedText: '\r', ...base } : { type: 'rawKeyDown', ...base });
  await send('Input.dispatchKeyEvent', { type: 'keyUp', ...base });
}
async function type(text) {
  await js(`(() => { const t = document.getElementById('cmp-text'); t.focus(); t.value = ''; t.dispatchEvent(new Event('input', { bubbles: true })); })()`);
  await send('Input.insertText', { text });
}
async function axe() {
  if (!(await js(`!!window.axe`))) await js(axeSource + '\n;true');
  return js(`axe.run(document, { resultTypes: ['violations'] }).then(r => r.violations.map(v => ({ id: v.id, nodes: v.nodes.map(n => n.target.join(' ') + ': ' + (n.failureSummary || '').split('\\n').slice(0, 2).join(' ')) })))`);
}
const page = `document.documentElement.scrollWidth - document.documentElement.clientWidth`;
const look = `(() => { const cc = document.getElementById('cc'), r = cc.getBoundingClientRect(), feed = document.getElementById('cc-feed');
  const vis = e => !!e && e.getClientRects().length > 0 && getComputedStyle(e).visibility !== 'hidden';
  const sheet = document.getElementById('details'), sr = sheet.getBoundingClientRect();
  return { left: Math.round(r.left), width: Math.round(r.width), bottom: Math.round(innerHeight - r.bottom), position: getComputedStyle(cc).position,
    pill: (document.getElementById('cc-pill') || {}).textContent, name: (cc.querySelector('.cc-name') || {}).textContent,
    cmds: [...document.querySelectorAll('#wb-chips .cc-cmd')].map(b => b.textContent.replace(/\\s+/g, ' ').trim()),
    you: [...feed.querySelectorAll('.cc-you')].map(e => e.textContent.replace(/^You( asked)?: /, '').trim()),
    runs: [...feed.querySelectorAll('.cc-run')].map(b => b.querySelector('.cc-run-h').textContent.replace(/\\s+/g, ' ').trim()),
    lines: [...feed.querySelectorAll('.cc-run.live [data-cc-lines] li')].map(l => l.textContent),
    question: !!feed.querySelector('#plan-card [data-pc-questions]'), planCard: !!feed.querySelector('#plan-card'),
    prompt: vis(document.getElementById('cmp-text')), promptInView: (t => { const b = t.getBoundingClientRect(); return b.top >= 0 && b.bottom <= innerHeight + 1; })(document.getElementById('cmp-text')),
    hint: (document.getElementById('cmp-hint') || {}).textContent, table: vis(document.getElementById('wb')), tableBtn: vis(cc.querySelector('[data-cc-table]')),
    sheetOpen: !sheet.hidden, sheetLeft: Math.round(sr.left), sheetInFrame: !sheet.hidden && cc.contains(sheet), sheetTab: (sheet.querySelector('[role=tab][aria-selected=true]') || {}).textContent || null,
    folded: document.getElementById('workbook').classList.contains('cc-folded'), page: ${page} }; })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable');
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });

  const widths = [['1440', 1440, 900], ['1280', 1280, 860], ['1024', 1024, 768], ['390', 390, 844], ['360', 360, 780]];
  for (let i = 0; i < widths.length; i++) {
    const [name, w, h] = widths[i];
    const [question, running, done] = sets[i].split(':');
    const o = out.widths[name] = {};
    const phone = w <= 880;

    // 2. Before the first run.
    await go(question, w, h);
    o.question = await js(look);
    o.axeQuestion = (name === '1440' || name === '1024' || name === '390') ? await axe() : [];
    await shot(`${name}-1-before-first-run`);

    // 3. Running.
    await go(running, w, h);
    o.running = await js(look);
    await play(`${i} line`);
    o.live = await until(`[...document.querySelectorAll('#cc-feed .cc-run.live [data-cc-lines] li')].some(l => l.textContent === 'Reading clinics.example: 6 new')`, 30000);
    o.liveLines = await js(`[...document.querySelectorAll('#cc-feed .cc-run.live [data-cc-lines] li')].map(l => l.textContent)`);
    await until(`(document.querySelector('#cc-feed .cc-run.live [data-cc-run-rows]') || {}).textContent === '1 new row'`, 30000);
    o.liveRows = await js(`(document.querySelector('#cc-feed .cc-run.live [data-cc-run-rows]') || {}).textContent`);
    // The running block follows the live pass's spend from the stream's state frames (cc-spend-live.js), with no reload
    // and no new feed: that line carried 25 credits.
    o.liveSpend = await until(`(document.querySelector('#cc-feed .cc-run.live [data-cc-run-spend]') || {}).textContent === '25 credits so far'`, 30000);
    o.liveSpendText = await js(`({ block: (document.querySelector('#cc-feed .cc-run.live [data-cc-run-spend]') || {}).textContent,
      header: (document.querySelector('#cc-spend .cc-spend-now') || {}).textContent })`);
    // The spend lines at this width, with a figure too long for one line and with a short one: each its own line, the
    // estimate under the figure and whole (Task 5c: compact labelled lines, never cut), in the figure's popover (spec item 19).
    o.spendWrap = await js(`(() => { const fig = document.querySelector('#cc-spend .cc-spend__fig'); if (fig.getAttribute('aria-expanded') !== 'true') fig.click();
      const p = document.getElementById('cc-spend-pop'), keep = p.innerHTML, out = {};
      for (const [k, now] of [['long', 'Spent 12,345 credits so far, about $3.10. Planning AI: about 695 credits, charged with run 3'], ['short', 'Spent 120 credits so far']]) {
        p.innerHTML = '<p class="cc-spend-now">' + now + '</p><p class="cc-spend-next">Next run: about 5,966 credits plus AI, not priced yet</p>';
        const n = p.querySelector('.cc-spend-now').getBoundingClientRect(), x = p.querySelector('.cc-spend-next'), xr = x.getBoundingClientRect();
        out[k] = { nextWidth: Math.round(xr.width), below: xr.top >= n.bottom - 1, inside: xr.right <= p.getBoundingClientRect().right + 0.5,
          whole: x.scrollWidth <= x.clientWidth + 1 && getComputedStyle(x).textOverflow !== 'ellipsis' };
      }
      p.innerHTML = keep; fig.click(); return out; })()`);
    await js(`document.querySelector('#cc-feed .cc-run:not(.live) [data-cc-log]').click()`);
    o.logOpen = await after(`!document.getElementById('details').hidden && !!document.querySelector('#act-log:not([hidden]) [data-log] li[data-seq]')`);
    o.log = await js(`(() => { const b = document.querySelector('#cc-feed .cc-run:not(.live)'); return { lines: document.querySelectorAll('#act-log [data-log] > li[data-seq]').length,
      inFeed: !!document.querySelector('#cc-feed [data-log]'), tab: document.querySelector('#details [role=tab][aria-selected=true]').textContent,
      part: document.querySelector('.act-switch [aria-selected=true]').textContent, text: b.querySelector('[data-cc-log]').textContent }; })()`);
    await shot(`${name}-2-running-log`);
    await js(`document.querySelector('#details [data-details-close]').click()`);
    await until(`document.getElementById('details').hidden`);
    await shot(`${name}-2-running`);
    o.axeRunning = (name === '1440' || name === '1024' || name === '390') ? await axe() : [];
    // Plan and Columns open over the table.
    await js(`document.querySelector('#wb-chips [data-cmd=plan]').click()`);
    o.plan = await after(`!document.getElementById('details').hidden && !!document.querySelector('#details-pane #plan-card')`) && await js(look);
    await shot(`${name}-3-plan-over-table`);
    await js(`document.querySelector('#details [data-details-close]').click()`);
    o.planClosed = await until(`document.getElementById('details').hidden`);
    if (phone) await js(`document.querySelector('[data-cc-show]') && document.querySelector('#workbook').classList.contains('cc-table-view') && document.querySelector('[data-cc-show]').click()`);
    await js(`document.querySelector('#wb-chips [data-cmd=columns]').click()`);
    o.columns = await after(`!document.getElementById('details').hidden && (document.querySelector('#details [role=tab][aria-selected=true]') || {}).textContent === 'Columns'`);
    await js(`document.querySelector('#details [data-details-close]').click()`);
    if (!phone) {
      // The frame stays put while the page scrolls; folded, a rail, still folded after a reload; unfolded again.
      await js(`window.scrollTo(0, 400)`);
      await until(`true`);
      o.scrolled = await js(`({ left: Math.round(document.getElementById('cc').getBoundingClientRect().left), bottom: Math.round(innerHeight - document.getElementById('cc').getBoundingClientRect().bottom), scrollY: Math.round(scrollY) })`);
      await js(`window.scrollTo(0, 0)`);
      await js(`document.querySelector('.cc-top [data-cc-fold]').click()`);
      o.folded = await js(look);
      await shot(`${name}-4-folded`);
      await go(running, w, h);
      o.foldedAfterReload = await js(look);
      await js(`document.querySelector('.cc-rail [data-cc-fold]').click()`);
      o.unfolded = await js(look);
      await go(running, w, h);   // the saved choice is open again
    } else {
      await js(`document.querySelector('[data-cc-table]').click()`);
      o.tableView = await js(look);
      await shot(`${name}-4-table-view`);
      await js(`document.querySelector('[data-cc-show]').click()`);
      o.backToCc = await js(look);
    }

    // 4. Done: the buttons, a note, a command not valid now, the limit.
    await go(done, w, h);
    o.done = await js(look);
    await type('Only include rows with a website');
    await key('Enter');
    o.saved = await after(`[...document.querySelectorAll('#cc-feed .cc-x[data-cc-kind=note]')].length === 1`);
    o.note = await js(`(() => { const x = [...document.querySelectorAll('#cc-feed .cc-x')].pop(); return { you: x.querySelector('.cc-you').textContent.replace(/^You: /, ''),
      said: x.querySelector('.cc-bubble p').textContent, chip: x.querySelector('.cc-chip').textContent, prompt: document.getElementById('cmp-text').value }; })()`);
    await shot(`${name}-5-note`);
    await type('/pause');
    await key('Enter');
    o.notNow = await after(`(x => !!x && x.getAttribute('data-cc-kind') === 'command' && /nothing to pause/.test(x.textContent))([...document.querySelectorAll('#cc-feed .cc-x')].pop())`);
    o.notNowPrompt = await js(`document.getElementById('cmp-text').value`);
    await play(`${i} limit`);
    await type('Prefer official sites');
    await key('Enter');
    o.limited = await after(`(x => !!x && x.getAttribute('data-cc-kind') === 'refused')([...document.querySelectorAll('#cc-feed .cc-x')].pop())`);
    o.limit = await js(`(() => { const x = [...document.querySelectorAll('#cc-feed .cc-x')].pop(); return { said: x.querySelector('.cc-bubble').textContent.trim(), prompt: document.getElementById('cmp-text').value, ok: x.hasAttribute('data-cmp-ok') }; })()`);
    await shot(`${name}-6-limit`);
    o.axeDone = (name === '1440' || name === '1024' || name === '390') ? await axe() : [];
    o.page = await js(page);
  }
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
}
process.stdout.write(JSON.stringify(out) + '\n');
