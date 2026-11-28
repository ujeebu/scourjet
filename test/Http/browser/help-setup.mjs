// Drives Help and Setup in headless Chrome against a real server (php -S, hosted, started by HelpSetupBrowserTest), at
// 1366 px and on a 390 px phone. Signed in: Setup, Behaviour has no "After each run" webhook card; the account menu
// holds Help, which opens the Help page in the app, the support address as a mailto link; the app's footer links Help.
// Signed out: the landing page's footer links Help, which opens in the sign-in pages' shell. Records what each page
// showed, whether anything scrolls sideways, and any script error or CSP refusal. With a shots dir it saves the screens.
// Chrome and the waits: cdp.mjs.
// Usage: node help-setup.mjs <chrome> <origin> <sessionCookie> <datasetId> <profileDir> [shotsDir]
import { writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const [chrome, origin, cookie, datasetId, profile, shots] = process.argv.slice(2);
const out = { pageErrors: [], cspViolations: [] };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
async function shot(name) {
  if (!shots) return;
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
async function load(path, ready) {
  const loaded = once('Page.loadEventFired', null, 60000, path + ' to load');
  const nav = await send('Page.navigate', { url: origin + path });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  if (nav.loaderId) await loaded;
  await js('document.fonts.ready.then(() => true)');
  if (ready) await until(ready, 30000);
}
// Nothing on the page is wider than the screen (clientWidth: a phone viewport widens innerWidth to fit what overflows).
const sideways = `document.documentElement.scrollWidth > document.documentElement.clientWidth`;
const setup = `(() => { const p = document.getElementById('details-pane'), text = p.textContent.replace(/\\s+/g, ' ');
  return { groups: [...p.querySelectorAll('section.sgc[id^="sgc-"]')].map(s => s.id.replace('sgc-', '')),
    behaviour: [...document.querySelectorAll('#ss-behaviour section.sgc .sgc-head h4')].map(h => h.textContent.trim()),
    webhook: /webhook/i.test(text) || !!p.querySelector('[name^="delivery"]'), afterEachRun: /After each run/.test(text),
    sideways: ${sideways} }; })()`;
const menu = `(() => { const m = document.getElementById('accountMenu');
  return { open: !m.hidden, links: [...m.querySelectorAll('a')].filter(a => a.offsetParent).map(a => [a.textContent.trim(), a.getAttribute('href')]),
    helpInView: (() => { const a = [...m.querySelectorAll('a')].find(x => x.textContent.trim() === 'Help'); if (!a) return false; const r = a.getBoundingClientRect(); return r.width > 0 && r.left >= 0 && r.right <= innerWidth && r.bottom <= innerHeight; })() }; })()`;
const help = `(() => { const c = document.querySelector('.help-card'), e = c && c.querySelector('[data-help-email]'), b = c && c.querySelector('a.btn.primary'), r = c ? c.getBoundingClientRect() : null;
  return { path: location.pathname, shell: document.body.className || (document.getElementById('accountMenu') ? 'app' : ''), app: !!document.getElementById('accountMenu'),
    h1: c && c.querySelector('h1').textContent, email: e && [e.textContent, e.getAttribute('href')], button: b && [b.textContent.trim(), b.getAttribute('href')],
    lines: c ? [...c.querySelectorAll('p')].map(p => p.textContent.replace(/\\s+/g, ' ').trim()) : [],
    card: r && { left: Math.round(r.left), right: Math.round(r.right), width: Math.round(r.width) }, viewport: innerWidth,
    footHelp: [...document.querySelectorAll('footer a')].filter(a => /^(Help|Aide|Ayuda)$/.test(a.textContent.trim())).map(a => a.getAttribute('href')),
    sideways: ${sideways} }; })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors.push((d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text);
    if (d.method === 'Log.entryAdded' && /Content Security Policy|Content-Security-Policy/i.test(d.params.entry.text || '')) out.cspViolations.push(d.params.entry.text);
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable'); await send('Log.enable');
  await send('Network.setCookie', { name: 'sj_session', value: cookie, url: origin, httpOnly: true, sameSite: 'Lax' });

  for (const [w, h, tag] of [[1366, 900, 'desktop'], [390, 844, 'phone']]) {
    await size(w, h);
    // Setup: summary first, Behaviour without the webhook card.
    await load('/datasets/' + datasetId + '#details=setup', `!!document.querySelector('#details-pane [data-sgc]')`);
    await js(`document.getElementById('ss-behaviour').scrollIntoView({ block: 'start' }), true`);
    out['setup_' + tag] = await js(setup);
    await shot('setup-behaviour-' + tag);
    // The account menu: Help among its links; it opens the Help page in the app.
    await load('/searches', `!!document.getElementById('accountMenu')`);
    await js(`document.querySelector('[data-menu-target="#accountMenu"]').click(), true`);
    await until(`!document.getElementById('accountMenu').hidden`, 10000);
    out['menu_' + tag] = await js(menu);
    await shot('account-menu-' + tag);
    const went = once('Page.loadEventFired', null, 30000, 'Help to open');
    await js(`[...document.querySelectorAll('#accountMenu a')].find(a => a.textContent.trim() === 'Help').click(), true`);
    await went;
    await until(`!!document.querySelector('.help-card')`, 20000);
    out['helpIn_' + tag] = await js(help);
    await shot('help-signed-in-' + tag);
  }

  // Signed out: the landing page's footer links Help, in the sign-in pages' shell; French too.
  await send('Network.clearBrowserCookies');
  for (const [w, h, tag] of [[1366, 900, 'desktop'], [390, 844, 'phone']]) {
    await size(w, h);
    await load('/', `!!document.querySelector('footer')`);
    out['landingFoot_' + tag] = await js(`[...document.querySelectorAll('footer a')].filter(a => a.textContent.trim() === 'Help').map(a => a.getAttribute('href'))`);
    const went = once('Page.loadEventFired', null, 30000, 'Help to open from the footer');
    await js(`[...document.querySelectorAll('footer a')].find(a => a.textContent.trim() === 'Help').click(), true`);
    await went;
    await until(`!!document.querySelector('.help-card')`, 20000);
    out['helpOut_' + tag] = await js(help);
    await shot('help-signed-out-' + tag);
  }
  await load('/fr/help', `!!document.querySelector('.help-card')`);
  out.helpFr = await js(help);
  out.cookieAfterSignedOut = await js(`document.cookie`);
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
  process.stdout.write(JSON.stringify(out) + '\n');
}
