// Drives the bell in headless Chrome against a real server (php -S, started by
// NotificationsBrowserTest, hosted, signed in with a session cookie), in the reader's own time zone
// (Asia/Tokyo, so a day is not UTC's). The page's clock can be moved on (window.__skew) to let time
// pass without waiting for it. Records what the page showed at each step:
//   the badge counts the ones not seen; opening the panel clears it (POST /notifications/seen) and
//   reads none; after a reload they are still unread; the words of each "when" come up to date when
//   the panel opens and at the next 15 s tick while it stays open, with no request of their own;
//   opening one reads it (POST /notifications/read before the page leaves); one that comes in while
//   the page is open is counted and toasted; on a phone the panel fits the screen and a long press on
//   a time shows the exact time and opens nothing; Mark all as read reads them all.
// With a shots dir it also saves the screens. Chrome and the waits: cdp.mjs.
// Usage: node notifications.mjs <chrome> <origin> <sessionCookie> <profileDir> <marksDir> [shotsDir]
// The marks dir: the driver writes want-new there and waits for added (the arrival's {id, ts}).
import { writeFileSync, readFileSync, existsSync } from 'node:fs';
import { launch, until as waitFor } from './cdp.mjs';
import { setTimeout as sleep } from 'node:timers/promises';

const [chrome, origin, cookie, profile, marks, shots] = process.argv.slice(2);
const out = {};
let browser = null, send, js, once;
// true once expr holds in the page; false when ms pass first (the step's own check then says what it saw).
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
const size = (w, h, mobile) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile });
const requests = [];   // what the page asked of the server: "METHOD /path"
const navigations = [];
async function shot(name) {
  if (!shots) return;
  const r = await send('Page.captureScreenshot', { format: 'png' });
  writeFileSync(`${shots}/${name}.png`, Buffer.from(r.data, 'base64'));
}
async function load(path) {
  const loaded = once('Page.loadEventFired', null, 60000, path + ' to load');
  const nav = await send('Page.navigate', { url: origin + path });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await loaded;
  await js('document.fonts.ready.then(() => true)');
}
// The bell as the page shows it, and the page's clock.
const bell = `(() => { const b = document.getElementById('bellBtn'), badge = b.querySelector('[data-menu-badge]'), all = document.querySelector('[data-notif-all]');
  return { badge: badge ? badge.textContent : null, label: b.getAttribute('aria-label'), open: b.getAttribute('aria-expanded') === 'true',
    markAll: !!all && !all.hidden, sections: [...document.querySelectorAll('#bellList .nsec')].map(s => s.textContent),
    items: [...document.querySelectorAll('#bellList a.nitem')].map(a => { const t = a.querySelector('time.nwhen'); return {
      id: a.getAttribute('data-id'), unread: a.classList.contains('unread'), isNew: a.hasAttribute('data-new'), dot: !!a.querySelector('.ndot'),
      weight: getComputedStyle(a.querySelector('b')).fontWeight, label: a.getAttribute('aria-label'),
      when: t && t.textContent, datetime: t && t.getAttribute('datetime'), title: t && t.title }; }),
    toasts: [...document.querySelectorAll('#sj-ntoasts .ntoast b')].map(b => b.textContent),
    now: Date.now() }; })()`;
// What the server keeps (the test's own request, never inside a window that counts the page's).
const server = `fetch('/notifications', { headers: { Accept: 'application/json' }, cache: 'no-store' }).then(r => r.json())
  .then(d => ({ unseen: d.unseen, unread: d.unread, items: d.items.map(n => [n.id, n.seen, n.read]) }))`;
const when = (id) => `(document.querySelector('#bellList a.nitem[data-id="${id}"] time.nwhen') || {}).textContent`;
const clickBell = () => js(`document.getElementById('bellBtn').click()`);

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  browser.on(d => {
    if (d.method === 'Network.requestWillBeSent') { const u = new URL(d.params.request.url); requests.push(d.params.request.method + ' ' + u.pathname); }
    if (d.method === 'Page.frameNavigated' && !d.params.frame.parentId) navigations.push(d.params.frame.url);
    if (d.method === 'Log.entryAdded' && /Content Security Policy|Content-Security-Policy/i.test(d.params.entry.text || '')) out.cspViolations = [...(out.cspViolations || []), d.params.entry.text];
    if (d.method === 'Runtime.exceptionThrown') out.pageErrors = [...(out.pageErrors || []), (d.params.exceptionDetails.exception || {}).description || d.params.exceptionDetails.text];
  });
  await send('Page.enable'); await send('Runtime.enable'); await send('Network.enable'); await send('Log.enable');
  await send('Network.setCookie', { name: 'sj_session', value: cookie, url: origin, httpOnly: true, sameSite: 'Lax' });
  await send('Emulation.setTimezoneOverride', { timezoneId: 'Asia/Tokyo' });
  await send('Page.addScriptToEvaluateOnNewDocument', { source: '(() => { const real = Date.now.bind(Date); window.__skew = 0; Date.now = () => real() + (window.__skew || 0); })();' });
  await send('Emulation.setFocusEmulationEnabled', { enabled: true });
  const ids = JSON.parse(readFileSync(marks + '/ids.json', 'utf8'));

  // 1. Desktop: the badge counts the two not seen; four in the panel, each saying when.
  await size(1280, 860, false);
  await load('/searches');
  out.path = await js('location.pathname');
  out.edition = await js(`document.documentElement.getAttribute('data-edition') || ''`);
  out.loaded = await js(bell);
  await shot('desktop-badge');

  // 2. Opening the panel: the badge clears at once, nothing turns read, the server keeps it.
  const seenAnswer = once('Network.responseReceived', p => /\/notifications\/seen$/.test(p.response.url), 20000, 'the answer to POST /notifications/seen');
  let mark = requests.length;
  await clickBell();
  out.badgeCleared = await until(`!document.querySelector('[data-menu-badge]')`, 5000);
  out.opened = await js(bell);
  out.seenStatus = (await seenAnswer).response.status;
  out.requestsOnFirstOpen = requests.slice(mark);
  await js(`document.activeElement && document.activeElement.blur && document.activeElement.blur()`);
  await shot('desktop-open');
  out.serverAfterOpen = await js(server);
  await clickBell();
  await until(`document.getElementById('bellBtn').getAttribute('aria-expanded') === 'false'`, 5000);
  out.closed = await js(bell);

  // 3. Loaded again (another device would see the same): no badge, still unread, no headings.
  await load('/searches');
  out.reloaded = await js(bell);

  // 4. The words come up to date with no request of their own: 3 h later, opening the panel says so;
  //    3 days later, the next tick says so while it stays open (its one request is the poll).
  out.whenBefore = await js(when(ids.fresh));
  mark = requests.length;
  await js('window.__skew = 3 * 3600 * 1000');
  await clickBell();
  out.updatedOnOpen = await until(`${when(ids.fresh)} !== ${JSON.stringify(out.whenBefore)}`, 5000);
  out.afterOpenLater = await js(bell);
  await sleep(300);   // a request the opening sent would show by now (none should)
  out.requestsOnOpenLater = requests.slice(mark);
  const before = await js(when(ids.fresh));
  const pollAnswer = once('Network.responseReceived', p => /\/notifications$/.test(new URL(p.response.url).pathname), 30000, 'the next poll');
  mark = requests.length;
  await js('window.__skew = 3 * 86400 * 1000');
  const t0 = Date.now();
  out.updatedOnTick = await until(`${when(ids.fresh)} !== ${JSON.stringify(before)}`, 25000);
  out.tickMs = Date.now() - t0;
  out.afterTick = await js(bell);
  await pollAnswer;
  out.requestsOnTick = requests.slice(mark);
  await js('window.__skew = 0');
  await clickBell();
  await until(`document.getElementById('bellBtn').getAttribute('aria-expanded') === 'false'`, 5000);

  // 5. Opening one reads it: the server has it before the page leaves, so the next page draws it read.
  await clickBell();
  mark = requests.length;
  const left = once('Page.loadEventFired', null, 60000, 'the page the notification opens');
  await js(`document.querySelector('#bellList a.nitem[data-id="${ids.twohours}"]').click()`);
  await left;
  await js('document.fonts.ready.then(() => true)');
  out.requestsOnClick = requests.slice(mark, mark + 2);
  out.afterClick = await js(bell);
  out.serverAfterClick = await js(server);

  // 6. One comes in while the page is open: counted as new and toasted.
  writeFileSync(marks + '/want-new', '1');
  await waitFor(() => existsSync(marks + '/added'), 'the test to add one', 30000);
  ids.arrived = JSON.parse(readFileSync(marks + '/added', 'utf8')).id;
  await js('window.sjNotifyPoll()');
  out.arrivedShown = await until(`(document.querySelector('[data-menu-badge]') || {}).textContent === '1'`, 15000);
  out.arrived = await js(bell);
  out.arrivedId = ids.arrived;

  // 7. Phone: the panel across the screen under the top bar, nothing sideways; opening clears the badge.
  await size(390, 844, true);
  await send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 1 });
  await load('/searches');
  out.phoneLoaded = await js(bell);
  await clickBell();
  out.phoneCleared = await until(`!document.querySelector('[data-menu-badge]')`, 5000);
  out.phone = await js(`(() => { const m = document.getElementById('bellMenu').getBoundingClientRect(), top = document.querySelector('header.top').getBoundingClientRect(),
    t = document.querySelector('#bellList time.nwhen'), tr = t.getBoundingClientRect();
    return { left: Math.round(m.left), right: Math.round(m.right), top: Math.round(m.top), barBottom: Math.round(top.bottom), width: innerWidth,
      overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth, timeShown: tr.width > 0 && tr.right <= innerWidth,
      timeSize: getComputedStyle(t).fontSize, sections: [...document.querySelectorAll('#bellList .nsec')].map(s => s.textContent) }; })()`);
  await js(`document.activeElement && document.activeElement.blur && document.activeElement.blur()`);
  await shot('phone-open');
  // A long press on the time of one seen and not read: its exact time beside it, nothing opened, still unread.
  const at = await js(`(() => { const r = document.querySelector('#bellList a.nitem[data-id="${ids.seen}"] time.nwhen').getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; })()`);
  const navs = navigations.length;
  mark = requests.length;
  await send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: at.x, y: at.y }] });
  await sleep(800);   // the gesture itself: a touch held past the 500 ms of a long press
  await send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
  out.tipShown = await until(`!!document.querySelector('#bellList .ntip')`, 3000);
  await sleep(300);   // a navigation or read the press sent would show by now (none should)
  out.longPress = await js(`(() => { const tip = document.querySelector('#bellList .ntip'), a = document.querySelector('#bellList a.nitem[data-id="${ids.seen}"]'), r = tip ? tip.getBoundingClientRect() : null;
    return { tip: tip && tip.textContent, role: tip && tip.getAttribute('role'), title: a.querySelector('time.nwhen').title, inside: !!r && r.left >= 0 && r.right <= innerWidth && r.top >= 0,
      unread: a.classList.contains('unread'), path: location.pathname, open: document.getElementById('bellBtn').getAttribute('aria-expanded') === 'true' }; })()`);
  out.longPressNavigations = navigations.length - navs;
  out.longPressRequests = requests.slice(mark);
  await shot('phone-longpress');

  // 8. Mark all as read: every one read at once, the button gone; the same after a reload.
  await js(`document.querySelector('[data-notif-all]').click()`);
  out.markedAll = await until(`!document.querySelector('#bellList a.nitem.unread') && document.querySelector('[data-notif-all]').hidden`, 10000);
  out.afterAll = await js(bell);
  out.serverAfterAll = await js(server);
  await load('/searches');
  out.afterAllReload = await js(bell);
} catch (e) { out.error = String(e && e.stack || e); }
console.log(JSON.stringify(out));
if (browser) await browser.close();
process.exit(0);
