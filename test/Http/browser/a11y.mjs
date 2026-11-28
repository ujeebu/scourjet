// The command center's accessibility checks (spec 2.6, 6.4, 7.2) in headless Chrome against a real server (php -S in
// the hosted edition, started by AccessibilityBrowserTest, signed in with a session cookie), on a finished search with
// 3 columns and one with 30:
//   1. axe (vendored, offline) finds no violation on the workbook at 1440, 1024 and 390 px: the command center with a
//      run's Log open, then a view open over the table (Setup); on a phone the Table view too;
//   2. no sideways page scroll at 1440, 1280, 1024, 900, 881, 880, 390 and 360 px, with 3 and 30 columns, the command
//      center open and folded (on a phone: it and the Table view); the grid scrolls inside its own box;
//   3. the views' tab list by keyboard: Right, Left, Home and End move the focus (roving tabindex) and select nothing;
//      Enter shows the focused tab;
//   4. landmarks: the table area is the page's main, the command center an aside beside it (not inside main), the views
//      an aside too; "Skip to the command center" after "Skip to content" puts the focus in its prompt (on a phone, from
//      the Table view, it shows the command center);
//   5. the command palette folds and shows the command center and opens the newest run's Log; the feed is a log that is
//      not read aloud; a run's Log too;
//   6. with reduced motion, nothing slides: the frame's and the sheet's transitions take no time;
//   7. Setup and Columns at 320 px: no sideways page scroll, every control inside the window, 44 px touch targets.
// Usage: node a11y.mjs <chrome> <origin> <cookie> <profileDir> <threeCols> <thirtyCols> <axePath> [--shots=<dir>]
import { writeFileSync, readFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const args = process.argv.slice(2);
const shots = (args.find(a => a.startsWith('--shots=')) || '').slice(8);
const [chrome, origin, cookie, profile, three, thirty, axePath] = args.filter(a => !a.startsWith('--shots='));
const axeSource = readFileSync(axePath, 'utf8');
const out = { axe: {}, sideways: {}, keys: {} };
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
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
async function go(id, w, h, hash = '') {
  await size(w, h);
  if (hash) {   // the same page with another #hash is no new load: leave it first
    const blank = once('Page.loadEventFired', null, 30000, 'a blank page');
    await send('Page.navigate', { url: 'about:blank' });
    await blank;
  }
  const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
  const nav = await send('Page.navigate', { url: `${origin}/datasets/${id}${hash}` });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await load;
  await until(`!!window.sjDetails && !!window.sjCc && ${settled}`);
}
const codes = { ArrowLeft: 37, ArrowRight: 39, Home: 36, End: 35, Enter: 13, Tab: 9 };
async function key(k, shift = false) {
  const base = { key: k, code: k, windowsVirtualKeyCode: codes[k], modifiers: shift ? 8 : 0 };
  // Enter as a keyboard types it (with its character), so a focused button is pressed as by a person.
  await send('Input.dispatchKeyEvent', k === 'Enter' ? { type: 'keyDown', text: '\r', unmodifiedText: '\r', ...base } : { type: 'rawKeyDown', ...base });
  await send('Input.dispatchKeyEvent', { type: 'keyUp', ...base });
}
const wide = `window.matchMedia('(min-width: 881px)').matches`;
const page = `document.documentElement.scrollWidth - document.documentElement.clientWidth`;
// The command center open or folded (wide), the command center or the Table view (narrow), as asked.
const ccOpen = `(window.matchMedia('(max-width: 880px)').matches ? !document.getElementById('workbook').classList.contains('cc-table-view')
  : !document.getElementById('workbook').classList.contains('cc-folded'))`;
async function cc(open) {
  if ((await js(ccOpen)) === open) return;
  await js(`window.sjCc.toggle()`);
  await until(`(${ccOpen}) === ${open} && ${settled}`);
}
// Run 1's Log, open in Activity's Full log over the table.
async function runLog() {
  await js(`document.querySelector('#cc-feed [data-cc-log]').click()`);
  await until(`!!document.querySelector('#act-log:not([hidden]) [data-log]') && ${settled}`);
}
async function axe(name) {
  if (!(await js(`!!window.axe`))) await js(axeSource + '\n;true');   // evaluated by DevTools: no eval in the page, the CSP stands
  const r = await js(`axe.run(document, { resultTypes: ['violations'] }).then(r => r.violations.map(v => ({ id: v.id, impact: v.impact,
    nodes: v.nodes.map(n => n.target.join(' ') + ': ' + (n.failureSummary || '').split('\\n').slice(0, 2).join(' ')) })))`);
  out.axe[name] = r;
}

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable');
  await send('Network.setCookie', { name: 'sj_session', value: cookie, url: new URL(origin).origin, httpOnly: true, sameSite: 'Lax' });
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });

  // 1. axe.
  for (const [w, h] of [[1440, 900], [1024, 768], [390, 844]]) {
    await go(three, w, h);
    await cc(true);
    await runLog();
    await axe(`${w}`);
    await shot(`axe-${w}`);
    await js(`window.sjDetails.open('setup')`);
    await until(`window.sjDetails.isOpen() && !!document.querySelector('#details-pane .setup') && ${settled}`);
    await axe(`${w}-view`);
    await shot(`axe-${w}-view`);
    await js(`window.sjDetails.close()`);
    await until(`!window.sjDetails.isOpen() && ${settled}`);
    if (w === 390) { await cc(false); await axe('390-table'); await shot('axe-390-table'); await cc(true); }
  }
  await go(thirty, 1440, 900);
  await axe('1440-30');

  // 2. No sideways page scroll.
  for (const [id, cols] of [[three, 3], [thirty, 30]]) {
    for (const w of [1440, 1280, 1024, 900, 881, 880, 390, 360]) {
      await go(id, w, w < 600 ? 800 : 860);
      const r = {};
      for (const open of [true, false]) {
        await cc(open);
        r[open ? 'open' : 'folded'] = await js(`({ page: ${page}, grid: (b => b ? b.scrollWidth - b.clientWidth : -1)(document.querySelector('.gridbox')), wide: ${wide} })`);
      }
      await cc(true);
      out.sideways[`${w}-${cols}`] = r;
    }
  }
  await go(thirty, 360, 780);
  await cc(false);
  await shot('360-30-table');
  await cc(true);

  // 3. The views' tab list by keyboard (manual activation).
  await go(three, 1280, 860);
  await js(`window.sjDetails.open('sources')`);
  await until(`window.sjDetails.isOpen() && ${settled}`);
  await js(`document.querySelector('#details [role=tab][aria-selected=true]').focus()`);
  const tabState = `(() => { const tabs = [...document.querySelectorAll('#details [role=tab]')];
    return { focused: document.activeElement && document.activeElement.getAttribute('data-tab'), selected: (tabs.find(t => t.getAttribute('aria-selected') === 'true') || {}).getAttribute('data-tab'),
      zero: tabs.filter(t => t.tabIndex === 0).map(t => t.getAttribute('data-tab')) }; })()`;
  out.keys.tabs = await js(`[...document.querySelectorAll('#details [role=tab]')].map(t => t.getAttribute('data-tab'))`);
  out.keys.start = await js(tabState);
  await key('ArrowRight'); out.keys.right = await js(tabState);
  await key('ArrowLeft'); await key('ArrowLeft'); out.keys.left = await js(tabState);
  await key('Home'); out.keys.home = await js(tabState);
  await key('ArrowLeft'); out.keys.wrap = await js(tabState);
  await key('End'); out.keys.end = await js(tabState);
  await key('ArrowLeft'); await key('ArrowLeft'); await key('ArrowLeft'); await key('Enter');
  await until(`document.querySelector('#details [role=tab][aria-selected=true]').getAttribute('data-tab') !== 'sources' && ${settled}`);
  out.keys.entered = await js(tabState);
  out.keys.pane = await js(`document.getElementById('details-pane').getAttribute('aria-labelledby')`);

  // 4. Landmarks and Skip to the command center.
  await go(three, 1280, 860);
  out.landmarks = await js(`(() => { const main = document.querySelector('main'), aside = document.getElementById('cc'), views = document.getElementById('details');
    const skips = [...document.querySelectorAll('a.skip')].map(a => a.textContent.trim() + ' ' + a.getAttribute('href'));
    return { mains: document.querySelectorAll('main, [role=main]').length, gridInMain: !!(main && main.contains(document.getElementById('wb'))),
      asideInMain: !!(main && main.contains(aside)), asideTag: aside.tagName, asideLabel: aside.getAttribute('aria-label'),
      viewsInMain: !!(main && main.contains(views)), viewsTag: views.tagName, viewsLabel: views.getAttribute('aria-label'), skips }; })()`);
  await js(`document.querySelector('a.skip[href="#cc"]').click()`);
  out.skipped = await js(`({ focus: document.activeElement && document.activeElement.id, inCc: document.getElementById('cc').contains(document.activeElement) })`);
  await go(three, 390, 844);
  await cc(false);
  await js(`document.querySelector('a.skip[href="#cc"]').click()`);
  await until(`(${ccOpen}) && ${settled}`);
  out.skippedPhone = await js(`({ shown: ${ccOpen}, focus: document.activeElement && document.activeElement.id, page: ${page} })`);

  // The command palette (Ctrl+K) folds and shows the command center and opens the newest run's Log.
  await go(three, 1280, 860);
  await js(`window.sjPalette.open()`);
  await until(`!!document.querySelector('#sjPaletteList [data-act]')`);
  out.paletteActs = await js(`[...document.querySelectorAll('#sjPaletteList [data-act]')].map(a => a.querySelector('b').textContent)`);
  await js(`document.querySelector('#sjPaletteList [data-act=cc]').click()`);
  out.paletteFolded = await until(`!(${ccOpen}) && ${settled}`);
  await js(`window.sjPalette.open(); window.sjPalette.filter('log')`);
  await key('Enter');
  out.paletteLog = await until(`!!document.querySelector('#act-log:not([hidden]) [data-log]') && ${settled}`);

  // 5. The feed and a run's Log: logs, not read aloud.
  const role = sel => `(l => l && { role: l.getAttribute('role'), live: l.getAttribute('aria-live'), label: l.getAttribute('aria-label') })(${sel})`;
  out.feedRole = await js(role(`document.getElementById('cc-feed')`));
  out.log = await js(role(`document.querySelector('#act-log [data-log]').parentElement`));

  // 7. Setup and Columns at 320 px: the page does not scroll sideways, and every control fits the window.
  for (const tab of ['setup', 'columns']) {
    await go(three, 320, 700, `#details=${tab}`);
    await until(`window.sjDetails.isOpen() && document.querySelector('#details [role=tab][aria-selected=true]').getAttribute('data-tab') === '${tab}' && !!document.querySelector('#details-pane form, #details-pane button') && ${settled}`);
    out[`at320${tab}`] = await js(`(() => { const vw = document.documentElement.clientWidth;
      const ctl = [...document.querySelectorAll('#details-pane input:not([type=hidden]), #details-pane select, #details-pane textarea, #details-pane button, #details-pane a, #details-pane label, #details-pane summary')]
        .filter(e => e.getClientRects().length && getComputedStyle(e).visibility !== 'hidden');
      // A row that scrolls sideways inside itself (the section nav, a chips row) may hold controls past the edge.
      const inScroller = e => { for (let p = e.parentElement; p && p.id !== 'details-pane'; p = p.parentElement) { const ox = getComputedStyle(p).overflowX; if ((ox === 'auto' || ox === 'scroll') && p.scrollWidth > p.clientWidth) return true; } return false; };
      const out = ctl.filter(e => { const r = e.getBoundingClientRect(); return (r.right > vw + 0.5 || r.left < -0.5) && !inScroller(e); })
        .map(e => (e.getAttribute('name') || e.textContent.trim().slice(0, 30) || e.tagName) + ' ' + Math.round(e.getBoundingClientRect().left) + '..' + Math.round(e.getBoundingClientRect().right));
      const small = ctl.filter(e => /^(BUTTON|SELECT|SUMMARY)$/.test(e.tagName) || (e.tagName === 'INPUT' && /^(text|number|search|url|email)$/.test(e.type)))
        .filter(e => e.getBoundingClientRect().height < 44 && !e.closest('[role=tablist]')).map(e => (e.getAttribute('name') || e.textContent.trim().slice(0, 30) || e.tagName) + ' ' + Math.round(e.getBoundingClientRect().height));
      return { page: ${page}, controls: ctl.length, outside: out, small }; })()`);
    await shot(`320-${tab}`);
  }

  // 6. Reduced motion: no slide.
  await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
  for (const [w, h] of [[1280, 860], [390, 844]]) {
    await go(three, w, h);
    out[`motion${w}`] = await js(`(() => { const secs = v => Math.max(0, ...v.split(',').map(x => parseFloat(x) * (x.trim().endsWith('ms') ? 0.001 : 1)));
      const t = e => { const c = getComputedStyle(e); return Math.max(secs(c.transitionDuration), secs(c.animationDuration)); };
      return { sheet: t(document.getElementById('details')), frame: t(document.getElementById('cc')), main: t(document.querySelector('.view.live')) }; })()`);
  }
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
}
process.stdout.write(JSON.stringify(out) + '\n');
