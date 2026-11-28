// Drives Details, Setup in headless Chrome against a real server (php -S, started by
// SetupApplyBrowserTest): Edit opens one group's form in place (a bottom sheet on a phone), Cancel
// puts it back unsaved, and a save while a pass runs opens "Apply this change", whose Esc saves
// nothing and whose Apply saves with the choice. Records what the page showed at each step.
// Chrome and the waits: cdp.mjs.
// Usage: node setup-apply.mjs <chrome> <workbookUrl> <profileDir>
import { launch, until as waitFor, within } from './cdp.mjs';
import { setTimeout as sleep } from 'node:timers/promises';

const [chrome, url, profile] = process.argv.slice(2);
const out = {};
let browser = null, send, js, once;
// true once expr holds in the page; false when ms pass first (the step's own check then says what it saw).
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
// The page has settled: no htmx request, swap or settle under way (focus moves at the settle, after
// the swap showed the answer), and no transition or finite animation running (a spinner's endless one aside).
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')
  && document.getAnimations().every(a => a.playState !== 'running' || a.effect.getComputedTiming().iterations === Infinity)`;
const after = (expr, ms = 20000) => until(`(${expr}) && ${settled}`, ms);
const key = async (k) => { await send('Input.dispatchKeyEvent', { type: 'keyDown', key: k, code: k, windowsVirtualKeyCode: k === 'Escape' ? 27 : 0 }); await send('Input.dispatchKeyEvent', { type: 'keyUp', key: k, code: k, windowsVirtualKeyCode: k === 'Escape' ? 27 : 0 }); };
const size = (w, h) => send('Emulation.setDeviceMetricsOverride', { width: w, height: h, deviceScaleFactor: 1, mobile: w < 600 });
const open = async () => {
  const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
  const nav = await send('Page.navigate', { url });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  if (nav.loaderId) await load;   // a new document (the same address again only moves to its #fragment)
  return after(`!!document.querySelector('#details-pane [data-sgc]')`);
};
const limits = `document.querySelector('#sgc-limits')`;
const card = `(() => { const c = ${limits}, f = c.querySelector('.sgc-form'), s = c.querySelector('.sum'), r = f.getBoundingClientRect();
  return { editing: c.classList.contains('editing'), formShown: !f.hidden && !!f.offsetParent, sumShown: !!s.offsetParent,
    position: getComputedStyle(f).position, bottom: Math.round(r.bottom), viewport: innerHeight, rows: f.querySelector('input[name="budget[max_rows]"]').value,
    others: [...document.querySelectorAll('#details-pane .sgc-form')].filter(x => x !== f && !x.hidden).length,
    summary: s.textContent.replace(/\\s+/g, ' ').trim(), focus: document.activeElement && document.activeElement.name || '' }; })()`;
try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  await send('Page.enable'); await send('Runtime.enable');

  // Desktop: summary first, every form closed.
  await size(1440, 900);
  out.loaded = await open();
  out.start = await js(`({ forms: document.querySelectorAll('#details-pane .sgc-form').length, open: [...document.querySelectorAll('#details-pane .sgc-form')].filter(f => !f.hidden).length,
    nav: [...document.querySelectorAll('#details-pane [data-snav]')].map(a => a.textContent) })`);
  // Edit opens just Limits, in place; Cancel puts it back unsaved.
  await js(`${limits}.querySelector('[data-sgc-edit]').click()`);
  out.edit = await js(card);
  await js(`(() => { const i = ${limits}.querySelector('input[name="budget[max_rows]"]'); i.value = '400'; i.dispatchEvent(new Event('input', { bubbles: true })); })()`);
  await js(`${limits}.querySelector('[data-sgc-cancel]').click()`);
  out.cancel = await js(card);
  await js(`${limits}.querySelector('[data-sgc-edit]').click()`);
  out.reopen = await js(card);
  // A save while the pass runs asks first; Esc closes it and nothing is saved.
  await js(`(() => { const i = ${limits}.querySelector('input[name="budget[max_rows]"]'); i.value = '400'; ${limits}.querySelector('.sgc-form button[type=submit]').click(); })()`);
  out.asked = await after(`!!document.querySelector('#sj-apply [data-apply-form]')`);
  out.dialog = await js(`({ options: [...document.querySelectorAll('#sj-apply input[name=apply]')].map(i => i.value + (i.checked ? '*' : '')),
    ok: document.querySelector('#sj-apply [data-apply-ok]').textContent, focus: document.activeElement && document.activeElement.value || '' })`);
  await js(`(() => { const r = document.querySelector('#sj-apply input[value=restart]'); r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); })()`);
  out.restartOk = await js(`(() => { const b = document.querySelector('#sj-apply [data-apply-ok]'); return b.textContent + '|' + b.className; })()`);
  await js(`(() => { const r = document.querySelector('#sj-apply input[value=next]'); r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); })()`);
  await key('Escape');
  await after(`!document.querySelector('#sj-apply [data-apply-form]')`, 15000);
  out.afterEsc = await js(`({ dialog: !!document.querySelector('#sj-apply [data-apply-form]'), sheetOpen: window.sjDetails.isOpen(), editing: ${limits}.classList.contains('editing') })`);
  out.savedAfterEsc = await js(`fetch(location.pathname + '/details/setup', { headers: { 'HX-Request': 'true' } }).then(r => r.text()).then(t => /up to <span class="n">400<\\/span>/.test(t))`);
  // Apply, From the next pass: saved, the summary says it, focus on the group's Edit.
  await js(`${limits}.querySelector('.sgc-form button[type=submit]').click()`);
  await after(`!!document.querySelector('#sj-apply [data-apply-form]')`);
  await js(`document.querySelector('#sj-apply [data-apply-ok]').click()`);
  out.saved = await after(`!!document.querySelector('#sgc-limits .msg.ok')`);
  out.afterApply = await js(`({ summary: ${limits}.querySelector('.sum').textContent.replace(/\\s+/g, ' ').trim(), note: ${limits}.querySelector('.msg.ok').textContent,
    focus: document.activeElement && document.activeElement.hasAttribute('data-sgc-edit') && !!document.activeElement.closest('#sgc-limits'), dialog: !!document.querySelector('#sj-apply [data-apply-form]') })`);

  // The section nav: each jump scrolls the pane only; the tab row and the nav stay in view, the
  // section's heading shows below the nav, the nav marks it and the focus is on it.
  const jumps = async () => {
    const r = [];
    for (const id of ['ss-limits', 'ss-duplicates', 'ss-danger', 'ss-behaviour', 'ss-what']) {
      // The jump, then the end of its smooth scroll (scrollend), or none at all when the pane was there already.
      await within(js(`new Promise(done => {
        const p = document.getElementById('details-pane'); let moved = false, frames = 0;
        const scrolled = () => { moved = true; };
        p.addEventListener('scroll', scrolled);
        p.addEventListener('scrollend', () => { p.removeEventListener('scroll', scrolled); done(true); }, { once: true });
        document.querySelector('#details-pane [data-snav][href="#${id}"]').click();
        (function frame() { if (moved) return; if (++frames >= 10) { p.removeEventListener('scroll', scrolled); return done(true); } requestAnimationFrame(frame); })();
      })`), 'the jump to ' + id, 30000);
      r.push(await js(`(() => { const s = document.getElementById('details'), t = s.querySelector('.tabs').getBoundingClientRect(),
        n = document.querySelector('#details-pane .snav').getBoundingClientRect(), h = document.querySelector('#${id} .ssec-h');
        const hb = h.getBoundingClientRect();
        return { id: '${id}', sheetTop: s.scrollTop, tabsShown: t.top >= 0 && t.bottom <= innerHeight, navShown: n.top >= 0 && n.bottom <= innerHeight,
          headingBelowNav: hb.top >= n.bottom - 1 && hb.top < innerHeight, current: (document.querySelector('#details-pane [data-snav][aria-current="true"]') || {}).textContent || '',
          focused: document.activeElement === h }; })()`));
    }
    return r;
  };
  out.loadedForNav = await open();
  out.navDesktop = await jumps();

  // Phone: the form is a bottom sheet over the page; Cancel closes it.
  await size(390, 844);
  out.phoneLoaded = await open();
  out.navPhone = await jumps();
  await js(`document.getElementById('details-pane').scrollTo(0, 0)`);
  await js(`${limits}.querySelector('[data-sgc-edit]').click()`);
  await after(`${limits}.classList.contains('editing')`, 15000);
  out.phone = await js(card);
  // The bottom sheet covers the section nav while it is open.
  out.sheetOverNav = await js(`(() => { const n = document.querySelector('#details-pane .snav').getBoundingClientRect(); const f = ${limits}.querySelector('.sgc-form');
    const at = document.elementFromPoint(n.left + 20, n.top + n.height / 2); return !!at && !at.closest('.snav'); })()`);
  out.phoneScroll = await js(`document.documentElement.scrollWidth - document.documentElement.clientWidth`);
  await js(`${limits}.querySelector('[data-sgc-cancel]').click()`);
  out.phoneCancel = await js(card);

  // Stop beside Pause in the command center, with its confirm; Keep running keeps it running, Stop stops it.
  await js(`document.querySelector('[data-details-close]').click()`);
  await after(`!window.sjDetails.isOpen()`, 15000);
  out.stopButton = await js(`(() => { const b = document.querySelector('#wb-chips button[data-cmd="stop"]'), r = b.getBoundingClientRect(), p = document.querySelector('#wb-chips button[data-cmd="pause"]').getBoundingClientRect();
    return { text: b.textContent, color: getComputedStyle(b).color, bg: getComputedStyle(b).backgroundColor, besidePause: Math.abs(r.top - p.top) < 4 && r.left > p.left, inView: r.right <= innerWidth }; })()`);
  await js(`document.querySelector('#wb-chips button[data-cmd="stop"]').click()`);
  await after(`!document.getElementById('sj-confirm').hidden`, 15000);
  out.stopConfirm = await js(`(() => { const o = document.getElementById('sj-confirm'); return { open: !o.hidden, title: document.getElementById('sj-confirm-title').textContent,
    msg: document.getElementById('sj-confirm-msg').textContent, cancel: document.getElementById('sj-confirm-cancel').textContent, ok: document.getElementById('sj-confirm-ok').textContent,
    okDanger: document.getElementById('sj-confirm-ok').classList.contains('danger'), status: document.getElementById('wb-state').getAttribute('data-status') }; })()`);
  await js(`document.getElementById('sj-confirm-cancel').click()`);
  await after(`document.getElementById('sj-confirm').hidden`, 15000);
  // Keep running must send nothing: a stop it sent would show here once answered. A window to watch
  // for something that must not happen (a slower machine can only see less of it, never fail it).
  await sleep(600);
  out.afterKeep = await js(`document.getElementById('wb-state').getAttribute('data-status')`);
  await js(`document.querySelector('#wb-chips button[data-cmd="stop"]').click()`);
  await after(`!document.getElementById('sj-confirm').hidden`, 15000);
  await js(`document.getElementById('sj-confirm-ok').click()`);
  await after(`document.getElementById('wb-state').getAttribute('data-status') !== 'running'`, 15000);
  out.afterStop = await js(`({ status: document.getElementById('wb-state').getAttribute('data-status'), path: location.pathname })`);
} catch (e) { out.error = String(e && e.stack || e); }
console.log(JSON.stringify(out));
if (browser) await browser.close();
process.exit(0);
