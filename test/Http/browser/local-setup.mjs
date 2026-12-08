// Drives the self-hosted first run in headless Chrome against a real server (php -S, production mode, started by
// LocalSetupBrowserTest) at one width: the setup code screen, the installer's link (the code in the fragment, sent once and
// cleared from the address bar), the admin password, the keys with their free checks (a stand-in for both providers: a
// refused key, never shown back, an accepted one, Ujeebu's credits left), "Later", the finish step, the demo search, Home
// with new searches off,
// the privacy page, sign-out and sign-in, and Settings' Password and Your data tabs. Records what each screen showed,
// whether anything scrolls sideways, and any script error or CSP refusal. With a shots dir it saves each screen.
// Chrome and the waits: cdp.mjs.
// Usage: node local-setup.mjs <chrome> <origin> <setupLink> <profileDir> <width> <height> <tag> [shotsDir]
import { writeFileSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';

const [chrome, origin, link, profile, width, height, tag, shots] = process.argv.slice(2);
const PASSWORD = 'a long admin password';
const out = { pageErrors: [], cspViolations: [], steps: [] };
let browser = null, send, js, once;
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms);
const sideways = `document.documentElement.scrollWidth > document.documentElement.clientWidth`;
async function step(name) {
  await js('document.fonts.ready.then(() => true)');
  const s = await js(`({ path: location.pathname, hash: location.hash, h1: (document.querySelector('h1') || {}).textContent || '', sideways: ${sideways} })`);
  out.steps.push({ name, ...s, h1: s.h1.replace(/\s+/g, ' ').trim() });
  if (shots) {
    const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true });
    writeFileSync(`${shots}/${String(out.steps.length).padStart(2, '0')}-${name}-${tag}.png`, Buffer.from(r.data, 'base64'));
  }
}
async function go(url, ready) {
  const loaded = once('Page.loadEventFired', null, 60000, url + ' to load');
  const nav = await send('Page.navigate', { url });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await loaded;
  if (ready) await until(ready, 30000);
}
// An action that loads another page (a form sent, a link followed), then what that page must show.
async function leadsTo(action, ready) {
  const loaded = once('Page.loadEventFired', null, 60000, 'the next page after ' + action);
  await js(action);
  await loaded;
  await until(ready, 30000);
}
const fill = (sel, v) => `(() => { const e = document.querySelector(${JSON.stringify(sel)}); e.value = ${JSON.stringify(v)}; e.dispatchEvent(new Event('input', { bubbles: true })); return true; })()`;

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors.push((d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text);
    if (d.method === 'Log.entryAdded' && /Content Security Policy|Content-Security-Policy/i.test(d.params.entry.text || '')) out.cspViolations.push(d.params.entry.text);
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Log.enable');
  await send('Emulation.setDeviceMetricsOverride', { width: +width, height: +height, deviceScaleFactor: 1, mobile: +width < 600 });

  // The setup code screen, as it opens without the link.
  await go(origin + '/setup', `!!document.getElementById('setup-token-form')`);
  out.lead = await js(`document.querySelector('.lead').textContent.trim()`);
  // A key or the setup code: masked text, never a password field (a password manager would fill the sign-in into it).
  const masked = (sel) => js(`[...new Set([...document.querySelectorAll(${JSON.stringify(sel)})].map(e => e.type + ' ' + getComputedStyle(e).webkitTextSecurity))]`);
  out.codeField = await masked('#setup-token-form input[name=token]');
  await step('setup-code');

  // The installer's link: the page reads the code from the fragment, clears it and sends it; the password step opens.
  await go('about:blank');
  await send('Page.navigate', { url: link });
  await until(`(document.querySelector('h1') || {}).textContent === 'Choose the admin password'`, 30000);
  out.addressAfterLink = await js(`location.href`);
  await step('password');

  await js(fill('input[name=password]', PASSWORD));
  await js(fill('input[name=password_again]', PASSWORD));
  await leadsTo(`document.querySelector('form[action="/setup/password"] button[type=submit]').click(), true`, `location.pathname === '/first-run/keys'`);
  await step('keys');
  out.keyFields = await masked('#keys-form input.secret, #keys-form input[type=password]');

  // The free checks, on click: an empty field says so; a typed key goes to the provider, which this test machine cannot reach.
  await js(`document.querySelector('button[hx-post="/first-run/check/ujeebu"]').click(), true`);
  await until(`!!document.querySelector('#check-ujeebu .msg')`);
  out.checkEmpty = await js(`document.querySelector('#check-ujeebu .msg').textContent.trim()`);
  const check = async (id, key) => {
    await js(`document.getElementById('check-${id}').innerHTML = '', true`);
    await js(fill('#key-' + id, key));
    await js(`document.querySelector('button[hx-post="/first-run/check/${id}"]').click(), true`);
    await until(`!!document.querySelector('#check-${id} .msg')`, 30000);
    return js(`document.querySelector('#check-${id} .msg').textContent.trim()`);
  };
  out.checkRefused = await check('anthropic', 'sk-ant-bad-browser-test-key-0123456789');
  out.keyShown = await js(`document.querySelector('#check-anthropic').innerHTML.includes('browser-test-key')`);
  await step('keys-refused');
  out.checkAccepted = await check('anthropic', 'sk-ant-good-browser-test-key-0123456789');
  out.checkUjeebu = await check('ujeebu', 'ujb-browser-test-key-01234');
  await step('keys-checked');
  // Choose providers: a page API chosen for search and for pages shows one key block, its own.
  await js(`['input[name=mode][value=choose]', 'input[name=search][value=scrapingbee]', 'input[name=pages][value=scrapingbee]'].forEach(q => document.querySelector(q).click()), true`);
  out.chooseKeys = await js(`[...document.querySelectorAll('#keys-form .lkey-one')].filter(e => e.offsetParent !== null).map(e => e.id)`);
  // Each key sits in the section its provider was chosen in: [the visible key's section, its id] each, and the notes shown.
  const keyPlaces = `[...document.querySelectorAll('#keys-form .lkey-one')].filter(e => e.offsetParent !== null)
    .map(e => [e.closest('fieldset').querySelector('legend').textContent.trim(), e.id])`;
  const notesShown = `[...document.querySelectorAll('#keys-form [data-same]')].filter(e => e.offsetParent !== null).map(e => e.textContent.trim())`;
  out.chooseSame = [await js(keyPlaces), await js(notesShown)];
  await step('keys-choose');
  await js(`document.querySelector('input[name=search][value=ujeebu]').click(), true`);
  out.chooseMixed = [await js(keyPlaces), await js(notesShown)];
  await step('keys-choose-mixed');
  await js(`document.querySelector('input[name=search][value=scrapingbee]').click(), true`);
  // The monthly AI limit: shown for a paid AI, hidden for a model on your own hardware (it costs nothing), shown again after.
  const limitShown = `(() => { const b = document.querySelector('[data-ai-limit]'); return !!b && b.offsetParent !== null && !b.querySelector('input').disabled; })()`;
  out.limitPaid = await js(limitShown);
  // An OpenAI-compatible endpoint left empty (the localhost placeholder) or on the local network is a model of your own: the
  // page ticks "It runs on my own hardware" itself; a public address unticks it; once the person sets the box, it is theirs.
  const typeEndpoint = (u) => js(`(() => { const e = document.querySelector('#compat-endpoint'); e.value = ${JSON.stringify(u)}; e.dispatchEvent(new Event('input', {bubbles: true})); return true; })()`);
  const freeTicked = `document.querySelector('input[name=free]').checked`;
  await js(`document.querySelector('input[name=ai][value=compatible]').click(), true`);
  out.limitCompatibleEmpty = [await js(limitShown), await js(freeTicked)];
  await step('keys-free-model');
  await typeEndpoint('https://openrouter.ai/api/v1');
  out.limitPublic = [await js(limitShown), await js(freeTicked)];
  await typeEndpoint('http://192.168.1.20:11434/v1');
  out.limitLan = [await js(limitShown), await js(freeTicked)];
  await js(`document.querySelector('input[name=free]').click(), true`);
  await typeEndpoint('http://localhost:11434/v1');
  out.limitUserUnticked = [await js(limitShown), await js(freeTicked)];
  await typeEndpoint('');
  await js(`document.querySelector('input[name=ai][value=anthropic]').click(), true`);
  out.limitBack = await js(limitShown);
  // Later: nothing typed is saved.
  await js(fill('#key-anthropic', '') + ' && ' + fill('#key-ujeebu', ''));

  // Later: the finish step, with the demo and the first searches off until the keys are added.
  await leadsTo(`[...document.querySelectorAll('a')].find(a => a.textContent.trim() === 'Later').click(), true`, `location.pathname === '/first-run/finish'`);
  out.finish = await js(`({ demo: !!document.querySelector('a.btn[href^="/datasets/"]'), examples: document.querySelectorAll('.lnext li a').length,
    off: document.querySelectorAll('.lnext[aria-disabled="true"]').length, cost: [...document.querySelectorAll('.lnext .hint')].map(p => p.textContent.trim()).pop() })`);
  await step('finish');

  await leadsTo(`document.querySelector('a.btn[href^="/datasets/"]').click(), true`, `!!document.getElementById('wb-title')`);
  out.demoTitle = await js(`document.getElementById('wb-title').textContent.trim()`);
  out.demoRows = await js(`document.querySelectorAll('tbody tr').length`);
  await step('demo');

  await go(origin + '/', `!!document.getElementById('go')`);
  out.home = await js(`({ why: (document.getElementById('go-why') || {}).textContent || '', start: document.getElementById('go').disabled,
    link: (document.querySelector('#go-why a') || {}).getAttribute ? document.querySelector('#go-why a').getAttribute('href') : '' })`);
  await step('home-keys-missing');

  await go(origin + '/privacy', `!!document.querySelector('.lprivacy')`);
  out.privacy = await js(`[...document.querySelectorAll('.lprivacy h2')].map(h => h.textContent.trim())`);
  await step('privacy');

  // Sign out from the account menu, then sign in again.
  await go(origin + '/searches', `!!document.getElementById('accountMenu')`);
  await js(`document.querySelector('[data-menu-target="#accountMenu"]').click(), true`);
  await until(`!document.getElementById('accountMenu').hidden`);
  out.menu = await js(`[...document.querySelectorAll('#accountMenu a, #accountMenu button')].filter(e => e.offsetParent).map(e => e.textContent.trim())`);
  await step('account-menu');
  await leadsTo(`document.querySelector('#accountMenu form[action="/logout"] button').click(), true`, `location.pathname === '/login'`);
  out.signedOut = await js(`(document.querySelector('.msg') || {}).textContent || ''`);
  await step('signed-out');
  await js(fill('input[name=password]', PASSWORD));
  await leadsTo(`document.querySelector('form[action="/login"] button[type=submit]').click(), true`, `location.pathname === '/'`);

  await go(origin + '/settings?tab=password', `!!document.querySelector('form[action="/settings/password"]')`);
  await step('settings-password');
  // Nothing filled as the page loads: read-only until a tap or the focus, then typed into as usual.
  const pw = `[...document.querySelectorAll('form[action="/settings/password"] input[type=password]')].map(e => [e.name, e.readOnly, e.value])`;
  out.pwOnLoad = await js(pw);
  await js(`document.querySelector('form[action="/settings/password"] input[name=current]').focus(), true`);
  await send('Input.insertText', { text: 'typed' });
  const at = await js(`(r => [r.x + r.width / 2, r.y + r.height / 2])(document.querySelector('form[action="/settings/password"] input[name=password]').getBoundingClientRect())`);
  for (const type of ['mousePressed', 'mouseReleased']) await send('Input.dispatchMouseEvent', { type, x: at[0], y: at[1], button: 'left', clickCount: 1 });
  await send('Input.insertText', { text: 'tapped' });
  out.pwTyped = await js(pw);
  await go(origin + '/settings?tab=data', `!!document.querySelector('.ldata')`);
  out.dataPlaces = await js(`[...document.querySelectorAll('.ldata dt')].map(d => d.textContent.trim())`);
  await step('settings-data');
} catch (e) {
  out.error = String(e && e.stack || e);
} finally {
  if (browser) await browser.close();
  process.stdout.write(JSON.stringify(out) + '\n');
}
