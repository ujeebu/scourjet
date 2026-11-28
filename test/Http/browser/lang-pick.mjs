// Drives the header's language control (Elements/lang_pick.elm.php, lang-pick.js) in headless Chrome against a real
// server (php -S, hosted, signed out, started by LangPickBrowserTest). The landing page in English and French at 1440 px
// and on a 390 px phone, closed and open: where the control sits (in the header, in view, beside Sign in), its links,
// axe (vendored, offline) closed and open, nothing scrolling sideways; opened with Enter, closed with Escape (focus back
// on its button), opened with a click and closed with a click beside it; the focus ring; Tab reaches it; the cookies
// the landing pages set. Then sign-up and the examples (the other two shells; the examples light and dark) on the phone,
// and the landing page with scripts off (the native <details> still opens). Records any script error or CSP refusal.
// Chrome and the waits: cdp.mjs.
// Usage: node lang-pick.mjs <chrome> <origin> <profileDir> <axePath> [shotsDir]
import { readFileSync, writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const [chrome, origin, profile, axePath, shots] = process.argv.slice(2);
const axeSource = readFileSync(axePath, 'utf8');
const out = { pageErrors: [], cspViolations: [], axe: {} };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
async function shot(name) {
  if (!shots) return;
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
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
    nodes: v.nodes.map(n => n.target.join(' ') + ': ' + (n.failureSummary || '').split('\\n').slice(0, 2).join(' ')) })))`);
}
const codes = { Enter: 13, Escape: 27, Tab: 9 };
async function key(k) {
  const base = { key: k, code: k, windowsVirtualKeyCode: codes[k] };
  await send('Input.dispatchKeyEvent', k === 'Enter' ? { type: 'keyDown', text: '\r', unmodifiedText: '\r', ...base } : { type: 'rawKeyDown', ...base });
  await send('Input.dispatchKeyEvent', { type: 'keyUp', ...base });
}
async function clickAt(x, y) {
  await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x, y });
  for (const type of ['mousePressed', 'mouseReleased']) await send('Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 });
}
const centre = sel => js(`(() => { const r = document.querySelector(${JSON.stringify(sel)}).getBoundingClientRect(); return [Math.round(r.left + r.width / 2), Math.round(r.top + r.height / 2)]; })()`);
const isOpen = `document.querySelector('details.lang-pick').open`;
// Where the control sits: in the header, in view, on Sign in's line; the menu in view when open; nothing wider than the screen.
const where = `(() => { const d = document.querySelector('details.lang-pick'); if (!d) return null;
  const box = e => { if (!e) return null; const r = e.getBoundingClientRect(); return { left: Math.round(r.left), right: Math.round(r.right), top: Math.round(r.top), bottom: Math.round(r.bottom), width: Math.round(r.width), height: Math.round(r.height) }; };
  // What sits right after it: Sign in on a wide landing page, the menu's button on a phone (Sign in folds into the menu).
  const s = d.querySelector('summary'), m = d.querySelector('.lang-pick-menu'), head = d.closest('header'),
    signin = head && ([...head.querySelectorAll('.lp-signin, a.btn, .lp-menu-btn')].find(e => e.offsetParent) || null);
  return { inHeader: !!head, header: box(head), button: box(s), menu: d.open ? box(m) : null, signin: box(signin), signinText: signin ? signin.textContent.trim() : '',
    label: s.textContent.replace(/\\s+/g, ' ').trim(), code: s.querySelector('.lang-pick-code').textContent, viewport: document.documentElement.clientWidth,
    links: [...d.querySelectorAll('.lang-pick-menu a')].map(a => [a.textContent.trim(), a.getAttribute('href'), a.getAttribute('hreflang'), a.getAttribute('lang'), a.getAttribute('aria-current')]),
    sideways: document.documentElement.scrollWidth > document.documentElement.clientWidth }; })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors.push((d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text);
    if (d.method === 'Log.entryAdded' && /Content Security Policy|Content-Security-Policy/i.test(d.params.entry.text || '')) out.cspViolations.push(d.params.entry.text);
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable'); await send('Log.enable');
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });

  for (const [w, h] of [[1440, 900], [390, 844]]) {
    await size(w, h);
    for (const lang of ['en', 'fr']) {
      const tag = `${lang}-${w}`, r = {};
      await load(lang === 'en' ? '/' : '/fr/');
      r.closed = await js(where);
      await axe(tag + '-closed');
      await shot(`landing-${tag}-closed`);
      // A click opens it, the menu under it, in view; a click beside it closes it.
      const [x, y] = await centre('details.lang-pick summary');
      await clickAt(x, y);
      r.clickOpens = await until(isOpen, 5000);
      r.open = await js(where);
      await axe(tag + '-open');
      await shot(`landing-${tag}-open`);
      await clickAt(Math.round(w / 2), 600);
      r.clickBesideCloses = await until(`!${isOpen}`, 5000);
      // Enter on the focused button opens it, with the focus ring; Escape closes it, focus back on its button.
      await js(`document.querySelector('details.lang-pick summary').focus(), true`);
      await key('Enter');
      r.openedByEnter = await until(isOpen, 5000);
      r.focusRing = await js(`(() => { const o = getComputedStyle(document.querySelector('details.lang-pick summary')); return o.outlineStyle + ' ' + o.outlineWidth + ' ' + o.outlineColor; })()`);
      await axe(tag + '-open-keyboard');
      await js(`document.querySelector('.lang-pick-menu a').focus(), true`);
      await key('Escape');
      r.escapeCloses = await until(`!${isOpen}`, 5000);
      r.focusAfterEscape = await js(`document.activeElement.matches('details.lang-pick summary')`);
      out['landing_' + tag] = r;
    }
  }

  // Tab from the top of the page reaches the control, after the header's links.
  await size(1440, 900);
  await load('/');
  const order = [];
  for (let i = 0; i < 10; i++) {
    await key('Tab');
    const a = await js(`(() => { const e = document.activeElement; return e.matches('details.lang-pick summary') ? 'lang' : (e.textContent || '').trim().slice(0, 30); })()`);
    order.push(a);
    if (a === 'lang') break;
  }
  out.tabOrder = order;
  out.cookiesAfterLanding = (await send('Network.getAllCookies')).cookies.map(c => c.name);

  // Sign-up (the sign-in pages' shell) and the examples (the public pages' shell, light and dark) on the phone.
  await size(390, 844);
  for (const [path, tag, dark] of [['/es/signup', 'signup-es', false], ['/fr/examples', 'examples-fr', false], ['/fr/examples', 'examples-fr-dark', true]]) {
    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: dark ? 'dark' : 'light' }] });
    await load(path);
    const r = { closed: await js(where) };
    await axe(tag + '-closed');
    await js(`document.querySelector('details.lang-pick summary').click(), true`);
    await until(isOpen, 5000);
    r.open = await js(where);
    await axe(tag + '-open');
    await shot(tag + '-390-open');
    out[tag] = r;
  }
  await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: 'light' }] });

  // Scripts off: the native <details> opens and closes on its own.
  await send('Emulation.setScriptExecutionDisabled', { value: true });
  await load('/fr/');
  const [x, y] = await centre('details.lang-pick summary');
  await clickAt(x, y);
  out.noScriptOpens = await until(isOpen, 5000);
  await send('Emulation.setScriptExecutionDisabled', { value: false });
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
  process.stdout.write(JSON.stringify(out) + '\n');
}
