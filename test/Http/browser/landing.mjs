// Drives the hosted home page (Views/home/landing.tpl.php, landing.css, landing.js) in headless Chrome against a real
// server (php -S, hosted, signed out, started by LandingBrowserTest). In English and French at 1440, 1024, 390 and 360 px
// with reduced motion: axe (vendored, offline), nothing wider than the screen, every section there, the trace drawn only
// beside a wide table, the controls big enough to tap on a phone. At 1440: pointing at another value moves the trace and
// its text to that value's page, leaving the table puts it back. On a phone: the header's menu opens with the links,
// Sign in and the action, Escape closes it. The hero's motion: it plays once and ends with every mark lit and every
// reading shown; reduced motion and scripts off show that final state at once. Running it yourself: the install command
// wraps inside its box at every width, Copy shows where the browser can copy and puts the command on the clipboard, and on
// a phone each way to run ScourJet is a card. Records script errors, CSP refusals and cookies. Chrome and the waits: cdp.mjs.
// Usage: node landing.mjs <chrome> <origin> <profileDir> <axePath> [shotsDir]
import { readFileSync, writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const [chrome, origin, profile, axePath, shots] = process.argv.slice(2);
const axeSource = readFileSync(axePath, 'utf8');
const out = { pageErrors: [], cspViolations: [], axe: {}, views: {} };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
const motion = (reduce) => send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: reduce ? 'reduce' : 'no-preference' }] });
async function shot(name) {
  if (!shots) return;
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
async function load(path) {
  const loaded = once('Page.loadEventFired', null, 60000, path + ' to load');
  const nav = await send('Page.navigate', { url: origin + path });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  if (nav.loaderId) await loaded;
  await js('document.fonts.ready.then(() => true)');
}
async function axe(name) {
  if (!(await js(`!!window.axe`))) await js(axeSource + '\n;true');   // evaluated by DevTools: no eval in the page, the CSP stands
  out.axe[name] = await js(`axe.run(document, { resultTypes: ['violations'] }).then(r => r.violations.map(v => ({ id: v.id, impact: v.impact,
    nodes: v.nodes.slice(0, 4).map(n => n.target.join(' ') + ': ' + (n.failureSummary || '').split('\\n').slice(0, 2).join(' ')) })))`);
}
const codes = { Escape: 27 };
async function key(k) {
  const base = { key: k, code: k, windowsVirtualKeyCode: codes[k] };
  await send('Input.dispatchKeyEvent', { type: 'rawKeyDown', ...base });
  await send('Input.dispatchKeyEvent', { type: 'keyUp', ...base });
}
async function move(x, y) { await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x, y }); }
async function clickAt(x, y) {
  await move(x, y);
  for (const type of ['mousePressed', 'mouseReleased']) await send('Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 });
}
const centre = sel => js(`(() => { const e = document.querySelector(${JSON.stringify(sel)}); e.scrollIntoView({ block: 'center' });
  const r = e.getBoundingClientRect(); return [Math.round(r.left + r.width / 2), Math.round(r.top + r.height / 2)]; })()`);

// What a view holds: its sections, sideways overflow, the trace, the open page and its text, the hero's state, and the
// controls a phone has to tap that are smaller than 40 px (a link inside a sentence is as tall as its line: WCAG's inline
// exception).
const view = `(() => {
  const ids = [...document.querySelectorAll('main [id]')].map(e => e.id);
  const path = document.querySelector('.lb-trace path');
  const on = [...document.querySelectorAll('.lb-pages li.on')].map(li => li.getAttribute('data-p'));
  const det = document.querySelector('.lb-pages li.on .lb-det');
  const small = [...document.querySelectorAll('header a, header summary, main a, main summary, main button, footer a')]
    .filter(e => e.offsetParent && !e.closest('details:not([open]) > :not(summary)') && !e.closest('.lb-rows, .lb-pages, .lb-anat, p, .lp-made'))
    .map(e => [e, e.getBoundingClientRect()])
    .filter(([e, r]) => r.width > 0 && r.height < 40)
    .map(([e, r]) => (e.textContent || e.getAttribute('aria-label') || '').trim().slice(0, 30) + ' ' + Math.round(r.height));
  return { sideways: document.documentElement.scrollWidth > document.documentElement.clientWidth, ids,
    trace: document.querySelectorAll('.lb-trace path').length, traceEnd: path ? path.getAttribute('d') : '',
    on, detail: det ? det.textContent.replace(/\\s+/g, ' ').trim() : '', sel: [...document.querySelectorAll('td.lb-sel')].map(td => td.textContent),
    anim: !!document.querySelector('.lb-anim'), lit: document.querySelectorAll('.lb-sentence .lb-m.on').length,
    marks: document.querySelectorAll('.lb-sentence .lb-m').length, readsOn: document.querySelectorAll('.lb-read.on').length,
    readsShown: [...document.querySelectorAll('.lb-read')].every(r => getComputedStyle(r).opacity === '1'),
    small: window.innerWidth < 600 ? small : [],
    cmdFits: (() => { const p = document.querySelector('[data-lb-cmd]'); return !!p && p.scrollWidth <= p.clientWidth; })(),
    copyShown: (() => { const c = document.querySelector('[data-lb-copy]'); return !!c && !!c.offsetParent; })(),
    ways: [...document.querySelectorAll('.lb-ways-t tbody tr')].map(tr => getComputedStyle(tr).display),
    waysFit: (() => { const t = document.querySelector('.lb-ways-t'), s = document.querySelector('#self-host');
      return !!t && t.getBoundingClientRect().right <= s.getBoundingClientRect().right + 0.5; })() }; })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors.push((d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text);
    if (d.method === 'Log.entryAdded' && /Content Security Policy|Content-Security-Policy/i.test(d.params.entry.text || '')) out.cspViolations.push(d.params.entry.text);
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable'); await send('Log.enable');
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });
  await motion(true);

  for (const lang of ['en', 'fr']) {
    for (const [w, h] of [[1440, 900], [1024, 768], [390, 844], [360, 740]]) {
      await size(w, h);
      await load(lang === 'en' ? '/' : '/fr/');
      const tag = `${lang}-${w}`;
      out.views[tag] = await js(view);
      await axe(tag);
      await shot('landing-' + tag);
    }
  }

  // At 1440: pointing at another value moves the trace to its page; leaving the table puts the traced value back.
  await size(1440, 900);
  await load('/');
  const [x, y] = await centre('.lb-rows tbody tr:first-child td.lb-c-start_date a');
  await move(x, y);
  await until(`document.querySelector('.lb-pages li[data-p="1"].on') !== null`, 5000);
  out.hover = await js(view);
  await move(5, 5);
  await until(`document.querySelector('.lb-pages li[data-p="2"].on') !== null`, 5000);
  out.left = await js(view);

  // Copy: the command, without its prompt, on the clipboard; the button says so.
  await send('Browser.grantPermissions', { origin, permissions: ['clipboardReadWrite', 'clipboardSanitizedWrite'] });
  const [cx, cy] = await centre('[data-lb-copy]');
  await clickAt(cx, cy);
  out.copied = await until(`document.querySelector('[data-lb-copy]').textContent === 'Copied'`, 5000);
  out.clipboard = await js(`navigator.clipboard.readText().catch(e => 'unread: ' + e.message)`);
  await shot('landing-en-1440-self-host');

  // On a phone: the menu opens with the links, Sign in and the action, and Escape closes it.
  await size(390, 844);
  await load('/');
  const [mx, my] = await centre('details.lp-menu summary');
  await clickAt(mx, my);
  out.menuOpens = await until(`document.querySelector('details.lp-menu').open`, 5000);
  out.menu = await js(`[...document.querySelectorAll('.lp-menu-pop a')].filter(a => a.getBoundingClientRect().height >= 40).map(a => a.textContent.trim() + ' ' + a.getAttribute('href'))`);
  out.menuInView = await js(`(() => { const r = document.querySelector('.lp-menu-pop').getBoundingClientRect(); return r.left >= 0 && r.right <= document.documentElement.clientWidth; })()`);
  await axe('en-390-menu');
  await shot('landing-en-390-menu');
  await key('Escape');
  out.menuCloses = await until(`!document.querySelector('details.lp-menu').open`, 5000);
  out.menuFocus = await js(`document.activeElement.matches('details.lp-menu summary')`);

  // The hero's one motion: it plays, then rests with every mark lit and every reading shown.
  await size(1440, 900);
  await motion(false);
  await load('/');
  out.playing = await js(`document.querySelector('.lb-anim') !== null && document.querySelectorAll('.lb-sentence .lb-m.on').length === 0`);
  out.played = await until(`document.querySelectorAll('.lb-read.on').length === 3`, 20000);
  await until(`[...document.querySelectorAll('.lb-read')].every(r => getComputedStyle(r).opacity === '1')`, 5000);
  out.afterMotion = await js(view);
  await shot('landing-en-1440-hero');
  await motion(true);

  // Scripts off: the final state, nothing hidden, the menu still a <details>.
  await send('Emulation.setScriptExecutionDisabled', { value: true });
  await load('/fr/');
  out.noScript = await js(view);
  await send('Emulation.setScriptExecutionDisabled', { value: false });
  out.cookies = (await send('Network.getAllCookies')).cookies.map(c => c.name);
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
  process.stdout.write(JSON.stringify(out) + '\n');
}
