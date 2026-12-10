// Drives Details, Setup in headless Chrome against a real server (php -S, started by
// SetupApplyBrowserTest): Edit opens one group's form in place (a bottom sheet on a phone), Cancel
// puts it back unsaved, a limit saved while a pass runs saves with no question, and a change that
// asks opens "Apply this change", whose Esc saves nothing and whose Apply saves with the choice;
// Stop and start over asks once more before anything is sent. Records what the page showed at each step.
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
  // A limit saved while the pass runs: no question, saved, said in the group, focus back on its Edit.
  await js(`(() => { const i = ${limits}.querySelector('input[name="budget[max_rows]"]'); i.value = '400'; ${limits}.querySelector('.sgc-form button[type=submit]').click(); })()`);
  out.saved = await after(`!!document.querySelector('#sgc-limits .msg.ok')`);
  out.afterLimits = await js(`({ summary: ${limits}.querySelector('.sum').textContent.replace(/\\s+/g, ' ').trim(), note: ${limits}.querySelector('.msg.ok').textContent,
    toast: (document.getElementById('sj-toast') || {}).textContent || '',
    focus: document.activeElement && document.activeElement.hasAttribute('data-sgc-edit') && !!document.activeElement.closest('#sgc-limits'), dialog: !!document.querySelector('#sj-apply [data-apply-form]') })`);

  // Reading pages saved while the pass runs asks first; Esc closes it and nothing is saved.
  const reading = `document.querySelector('#sgc-reading')`;
  const pick = (v) => js(`(() => { const r = document.querySelector('#sj-apply input[value=${v}]'); r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); })()`);
  const saveReading = (v) => js(`(() => { const c = ${reading}; if (!c.classList.contains('editing')) c.querySelector('[data-sgc-edit]').click();
    const r = c.querySelector('input[name=enrich][value=${v}]'); r.checked = true; c.querySelector('.sgc-form button[type=submit]').click(); })()`);
  await saveReading('off');
  out.asked = await after(`!!document.querySelector('#sj-apply [data-apply-form]')`);
  out.dialog = await js(`({ options: [...document.querySelectorAll('#sj-apply input[name=apply]')].map(i => i.value + (i.checked ? '*' : '')),
    ok: document.querySelector('#sj-apply [data-apply-ok]').textContent, focus: document.activeElement && document.activeElement.value || '' })`);
  await pick('restart');
  out.restartOk = await js(`(() => { const b = document.querySelector('#sj-apply [data-apply-ok]'); return b.textContent + '|' + b.className; })()`);
  await pick('next');
  await key('Escape');
  await after(`!document.querySelector('#sj-apply [data-apply-form]')`, 15000);
  out.afterEsc = await js(`({ dialog: !!document.querySelector('#sj-apply [data-apply-form]'), sheetOpen: window.sjDetails.isOpen(), editing: ${reading}.classList.contains('editing') })`);
  const readingSaved = `fetch(location.pathname + '/details/setup', { headers: { 'HX-Request': 'true' } }).then(r => r.text()).then(t => /<dd>Off: the listing only/.test(t))`;
  out.savedAfterEsc = await js(readingSaved);
  // Apply, From the next run: saved, the group says it, focus on its Edit.
  await saveReading('off');
  await after(`!!document.querySelector('#sj-apply [data-apply-form]')`);
  await js(`document.querySelector('#sj-apply [data-apply-ok]').click()`);
  out.appliedNext = await after(`!!document.querySelector('#sgc-reading .msg.ok')`);
  out.afterApply = await js(`({ summary: ${reading}.querySelector('.sum').textContent.replace(/\\s+/g, ' ').trim(), note: ${reading}.querySelector('.msg.ok').textContent,
    focus: document.activeElement && document.activeElement.hasAttribute('data-sgc-edit') && !!document.activeElement.closest('#sgc-reading'), dialog: !!document.querySelector('#sj-apply [data-apply-form]') })`);

  // Stop and start over: Apply asks once more, over the dialog, with Start over's words and its row count. Every save the
  // page sends from here is recorded (htmx:configRequest); once held, it is recorded and not sent, so the search runs on.
  await js(`(() => { window.__posts = []; window.__hold = false;
    document.addEventListener('htmx:configRequest', e => { const d = e.detail; if ((d.verb || '').toLowerCase() !== 'post' || !/\\/settings$/.test(d.path || '')) return;
      const f = d.formData, v = (k) => f ? f.get(k) : d.parameters[k];
      window.__posts.push({ apply: v('apply'), apply_confirmed: v('apply_confirmed'), group: v('group'), enrich: v('enrich') });
      if (window.__hold) { e.preventDefault(); d.elt.querySelectorAll('input[type=hidden][name=apply], input[type=hidden][name=apply_confirmed]').forEach(i => i.remove()); } }); })()`);
  await saveReading('auto');
  out.askedAgain = await after(`!!document.querySelector('#sj-apply [data-apply-form]')`);
  await js(`window.__posts = []`);   // the save that asked
  await pick('restart');
  const confirmShown = `(() => { const o = document.getElementById('sj-confirm'), r = o.querySelector('.modal').getBoundingClientRect();
    const at = document.elementFromPoint(r.left + r.width / 2, r.top + 12);
    return { open: !o.hidden, title: document.getElementById('sj-confirm-title').textContent, msg: document.getElementById('sj-confirm-msg').textContent,
      ok: document.getElementById('sj-confirm-ok').textContent, okDanger: document.getElementById('sj-confirm-ok').classList.contains('danger'),
      onTop: !!at && !!at.closest('#sj-confirm'), dialog: !!document.querySelector('#sj-apply [data-apply-form]'), posts: window.__posts.length }; })()`;
  const afterConfirm = `({ confirmOpen: !document.getElementById('sj-confirm').hidden, dialog: !!document.querySelector('#sj-apply [data-apply-form]'),
    checked: (document.querySelector('#sj-apply input[name=apply]:checked') || {}).value || '', focus: !!document.activeElement && document.activeElement.hasAttribute('data-apply-ok') })`;
  await js(`document.querySelector('#sj-apply [data-apply-ok]').click()`);
  await after(`!document.getElementById('sj-confirm').hidden`, 15000);
  out.confirm = await js(confirmShown);
  // Cancel: back to the dialog, nothing sent.
  await js(`document.getElementById('sj-confirm-cancel').click()`);
  await after(`document.getElementById('sj-confirm').hidden`, 15000);
  await sleep(600);   // a window to watch for a save that must not be sent
  out.afterConfirmCancel = await js(afterConfirm);
  out.postsAfterCancel = await js(`window.__posts.length`);
  // Esc on the confirm: the same, the dialog stays.
  await js(`document.querySelector('#sj-apply [data-apply-ok]').click()`);
  await after(`!document.getElementById('sj-confirm').hidden`, 15000);
  await key('Escape');
  await after(`document.getElementById('sj-confirm').hidden`, 15000);
  await sleep(600);
  out.afterConfirmEsc = await js(afterConfirm);
  out.postsAfterEsc = await js(`window.__posts.length`);
  // OK: the change is sent with apply=restart and apply_confirmed=1 (held here: the search's start over itself is the server tests').
  await js(`window.__hold = true; document.querySelector('#sj-apply [data-apply-ok]').click()`);
  await after(`!document.getElementById('sj-confirm').hidden`, 15000);
  await js(`document.getElementById('sj-confirm-ok').click()`);
  await until(`window.__posts.length > 0`, 15000);
  out.restartSent = await js(`({ posts: window.__posts, dialog: !!document.querySelector('#sj-apply [data-apply-form]'), confirmOpen: !document.getElementById('sj-confirm').hidden })`);
  await js(`window.__hold = false`);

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
