// Drives the steering clarity flow (operator feedback 2026-11-18, spec 6.1) in headless Chrome against a real server
// (php -S with test/Support/steer-test-router.php, started by SteeringClarityBrowserTest), at 1280, 1024 and 360 px,
// each width on its own finished search of three runs, in the command center (spec 6.4):
//   1. the toolbar names the run ("Run 3"), the status says Done, the feed has the three runs' blocks, Find more is plain;
//   2. a note typed in the prompt, Enter: the reply says it is saved, its chip "Waiting for the next run", the prompt
//      clears and Find more names the note, with no reload;
//   3. Find more: the plan card in the feed names run 4 and the note; Proceed: run 4 is queued (the toolbar says Run 4);
//   4. the test runs run 4 (its want file "<key> run"): the live stream turns the note's chip to "Used in run 4" with
//      no reload, and run 4's Log, opened inline from its block, starts with the note.
// After every step nothing scrolls the page sideways. With a shots dir it saves the steps' screenshots.
// Usage: node steering-clarity.mjs <chrome> <origin> <profileDir> <stepsDir> <key:datasetId>... [--shots=<dir>]
import { writeFileSync, existsSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, origin, profile, steps, ...rest] = args.filter(a => !a.startsWith('--shots='));
const searches = rest.map(s => s.split(':'));
const out = { widths: {} };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
// No htmx request, swap or settle under way, and no finite animation running (the sheet's slide, the strip rising in).
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')
  && document.getAnimations().every(a => a.playState !== 'running' || a.effect.getComputedTiming().iterations === Infinity)`;
const after = (expr, ms = 20000) => until(`(${expr}) && ${settled}`, ms);
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
async function shot(name, full = false) {
  if (!shots) return;
  await until(settled, 5000);
  await js(`document.activeElement && document.activeElement.blur && document.activeElement.blur()`);
  const params = { format: 'png' };
  if (full) {
    const m = await send('Page.getLayoutMetrics');
    params.captureBeyondViewport = true;
    params.clip = { x: 0, y: 0, width: m.cssContentSize.width, height: Math.min(m.cssContentSize.height, 4000), scale: 1 };
  }
  const r = await send('Page.captureScreenshot', params);
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
// The test plays a step on the server's storage: ask for it by name, wait until it says it is done.
async function play(name) {
  writeFileSync(`${steps}/want`, name);
  if (!(await waitFor(() => existsSync(`${steps}/done-${name}`), 'the test to play ' + name, 60000).then(() => true, () => false))) throw new Error('the test did not play ' + name);
}
const overflow = `document.documentElement.scrollWidth - document.documentElement.clientWidth`;
// What shows: the toolbar's run, the command center's status, its buttons, the runs' blocks, and each note in the feed
// (the words as sent, its chip).
const look = `(() => {
  const t = s => { const e = document.querySelector(s); return e ? e.textContent.replace(/\\s+/g, ' ').trim() : null; };
  const words = e => { if (!e) return null; const c = e.cloneNode(true); c.querySelectorAll('.sr-only').forEach(x => x.remove()); return c.textContent.trim(); };
  return { run: t('#wb-run'), pill: t('#cc-pill'), cmds: [...document.querySelectorAll('#wb-chips [data-cmd]')].map(b => b.textContent.replace(/\\s+/g, ' ').trim()),
    runs: [...document.querySelectorAll('#cc-feed .cc-run .cc-run-h b')].map(b => b.textContent),
    notes: [...document.querySelectorAll('#cc-feed .cc-x')].filter(x => x.querySelector('.cc-chip')).map(x => [words(x.querySelector('.cc-you')), x.querySelector('.cc-chip').textContent]),
    overflow: ${overflow}, loads: window.__loads || 0 };
})()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable');
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });
  // Counts the page's loads, so a reload is seen (sessionStorage survives one, a variable does not).
  await send('Page.addScriptToEvaluateOnNewDocument', { source: `try { sessionStorage.setItem('loads', String(1 + (+sessionStorage.getItem('loads') || 0))); window.__loads = +sessionStorage.getItem('loads'); } catch (e) {}` });

  const widths = [['desktop', 1280, 860], ['laptop', 1024, 768], ['phone', 360, 780]];
  for (let i = 0; i < widths.length; i++) {
    const [name, w, h] = widths[i];
    const [key, id] = searches[i];
    const o = out.widths[name] = { key };
    await size(w, h);
    const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
    const nav = await send('Page.navigate', { url: `${origin}/datasets/${id}` });
    if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
    await load;
    await js('document.fonts.ready.then(() => true)');
    await until(`!!window.sjDetails && !!window.sjCc`);   // the page's scripts (deferred) have run
    o.atLoad = await js(look);
    await shot(`${name}-1-loaded`, true);

    // 2. A note, typed in the prompt, sent with Enter, saved.
    await js(`document.getElementById('cmp-text').focus()`);
    await js(`(() => { const t = document.getElementById('cmp-text'); t.value = 'Only include rows with a website'; t.dispatchEvent(new Event('input', { bubbles: true })); })()`);
    await js(`document.getElementById('cmp-text').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }))`);
    o.saved = await after(`!!document.querySelector('#cc-feed .cc-x[data-cc-kind=note] .cc-chip')`);
    o.afterSave = await js(`(() => Object.assign(${look}, { msg: (document.querySelector('#cc-feed .cc-x[data-cc-kind=note] .cc-bubble p') || {}).textContent || null,
      input: document.getElementById('cmp-text').value,
      replyInView: (() => { const x = [...document.querySelectorAll('#cc-feed .cc-x')].pop(), f = document.getElementById('cc-feed').getBoundingClientRect(), r = x.getBoundingClientRect();
        return r.bottom <= f.bottom + 1 && r.top >= f.top - 1; })() }))()`);
    await shot(`${name}-2-note-saved`);

    // 3. Find more: the plan waits, its card in the feed; Proceed there: run 4 queued.
    await js(`document.querySelector('#wb-chips [data-cmd="more"]').click()`);
    o.ready = await after(`!!document.querySelector('#cc-feed .cc-plan #plan-card .pc-go')`);
    o.who = await js(`document.querySelector('#cc-feed .cc-plan .cc-who').textContent`);
    o.card = await js(`(() => { const out = {}; document.querySelectorAll('#plan-card .pc-line').forEach(l => {
      const dd = l.querySelector('dd').cloneNode(true); dd.querySelectorAll('.pc-ed, details, form, .pc-pen, a').forEach(e => e.remove());
      out[l.querySelector('dt').firstChild.textContent.trim()] = dd.textContent.replace(/\\s+/g, ' ').trim(); }); return out; })()`);
    o.atReady = await js(look);
    await shot(`${name}-3-plan-ready`);
    await js(`document.querySelector('#plan-card .pc-go .btn.primary').click()`);
    o.queued = await after(`document.getElementById('wb-state').getAttribute('data-status') === 'running'`);
    await after(`!document.querySelector('#cc-feed #plan-card')`);
    o.atQueued = await js(look);

    // 4. Run 4 runs (the test plays the worker): the stream turns the note.
    await play(`${key} run`);
    o.used = await until(`[...document.querySelectorAll('#cc-feed .cc-x .cc-chip')].some(e => e.textContent === 'Used in run 4')`, 30000);
    o.done = await until(`document.getElementById('wb-state').getAttribute('data-status') === 'done'`, 30000);
    await after(`(${look}).runs.length === 4`);
    o.afterRun = await js(look);
    await shot(`${name}-4-note-used`);

    // Run 4's Log, in Activity's Full log: the note it started with, first.
    await js(`[...document.querySelectorAll('#cc-feed .cc-run')].find(r => r.getAttribute('data-run-n') === '4').querySelector('[data-cc-log]').click()`);
    o.logLoaded = await after(`!!document.querySelector('#act-log:not([hidden]) [data-log][data-fold]')`);
    o.log = await js(`(() => { const li = [...document.querySelectorAll('#act-log [data-log] > li[data-seq]')];
      return { first: li[0] ? li[0].querySelector('.lmsg').textContent.trim() : null, overflow: ${overflow} }; })()`);
    await js(`(() => { const f = document.getElementById('cc-feed'), r = document.querySelector('#cc-feed .cc-run[data-run-n="4"]'); f.scrollTop = Math.max(0, f.scrollTop + r.getBoundingClientRect().top - f.getBoundingClientRect().top - 20); })()`);
    await shot(`${name}-5-log`);
    o.loads = await js(`window.__loads || 0`);
  }
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
}
process.stdout.write(JSON.stringify(out) + '\n');
