// Drives the workbook of a search in headless Chrome against a real server (php -S, started by
// WorkbookHeaderBrowserTest) while the test plays the search on the server's storage: the page is
// opened while the search plans (no columns yet, as a search started from a prompt is), the
// planner writes its columns, rows arrive, one is filled in place, two are cut, a pass adds the
// request's own columns, the person adds one (Apply this change), more rows, a state change, the
// rows cleared (the stream says reload), the pass ending. After each event it records what the
// grid's header shows. A step the test plays is asked for by a `want` file holding its name; the
// test answers with `done-<name>`. Chrome and the waits: cdp.mjs.
// Usage: node workbook-header.mjs <chrome> <baseUrl> <profileDir> <stepDir> <desktopDatasetId> <phoneDatasetId>
import { launch, until as waitFor } from './cdp.mjs';
import { writeFileSync, renameSync, existsSync } from 'node:fs';

const [chrome, base, profile, dir, desktopId, phoneId] = process.argv.slice(2);
const out = { desktop: [], phone: [] };
let browser = null, send, js, once;
// true once expr holds in the page; false when ms pass first (the step's own look then says what it saw).
const until = (expr, ms = 20000) => waitFor(() => js(expr), expr, ms).then(() => true, e => { if (/^waited /.test(e.message)) return false; throw e; });
// The test plays one step on the server's storage; resolves once it has.
const play = async (name) => {
  writeFileSync(dir + '/want.tmp', name);
  renameSync(dir + '/want.tmp', dir + '/want');
  await waitFor(() => existsSync(dir + '/done-' + name), 'the test to play ' + name, 60000, 25);
};
// The page loaded and its stream open; loads counts the documents this tab loaded (a reload adds one).
const live = `document.readyState === 'complete' && !!window.sjWorkbook && window.__open > 0`;
const settled = `!document.querySelector('.htmx-request, .htmx-swapping, .htmx-settling')`;
// What the header shows: its column names; whether every named header cell is drawn (laid out, not
// hidden, not faded) and the header row is what shows at the top of the grid box, in the window; the
// data cells of each row (a row's values line up under the names only when the counts match).
const look = `(() => {
  const head = document.getElementById('wb-head'), box = document.getElementById('wb-gridbox');
  const loads = +sessionStorage.getItem('sj-test-loads');
  if (!head || !box) return { head: false, loads };
  const named = [...head.querySelectorAll('tr.names th[data-col]')];
  const b = box.getBoundingClientRect(), r = head.getBoundingClientRect();
  const drawn = named.every(th => { const q = th.getBoundingClientRect(), cs = getComputedStyle(th); return q.width > 0 && q.height > 0 && cs.visibility === 'visible' && cs.display !== 'none'; });
  let faded = false;
  for (let e = head; e && e !== document.body; e = e.parentElement) { if (+getComputedStyle(e).opacity < 0.99) faded = true; }
  // The header cell at the left edge of the box (the first name past the row numbers), as a person sees it.
  const th = head.querySelector('tr.names th:not(.rh):not(.why)'), q = th.getBoundingClientRect();
  const at = document.elementFromPoint(Math.max(q.left, b.left + 44) + 6, q.top + q.height / 2);
  // Every row is on the page, cut ones too (the row views hide them): the rows a person sees are the ones not hidden.
  const rows = [...document.querySelectorAll('#wb-rows tr:not(.ghost)')];
  return { head: true, loads, names: named.map(t => t.querySelector('.hdn').textContent), drawn, faded,
    shows: !!at && !!at.closest('#wb-head'), atTop: Math.abs(r.top - b.top) <= 2, inWindow: r.top >= 0 && r.bottom <= innerHeight,
    rows: rows.filter(tr => !tr.hidden).length, cells: [...new Set(rows.map(tr => [...tr.children].filter(c => !c.matches('.rh, .why, .nsrc, .src, .act')).length))],
    status: (document.getElementById('wb-state') || { getAttribute: () => '' }).getAttribute('data-status') };
})()`;
const names = (n) => `document.querySelectorAll('#wb-head tr.names th[data-col]').length === ${n}`;
const rows = (n) => `[...document.querySelectorAll('#wb-rows tr:not(.ghost)')].filter(tr => !tr.hidden).length === ${n}`;
const record = async (list, step, waited) => { list.push({ step, waited, ...(await js(look)) }); };
// A document loaded since the last look (the page was rendered again).
const reloaded = (list) => `+sessionStorage.getItem('sj-test-loads') > ${list[list.length - 1].loads}`;
const open = async (id) => {
  const load = once('Page.loadEventFired', null, 60000, 'the workbook to load');
  const nav = await send('Page.navigate', { url: base + '/datasets/' + id });
  if (nav.errorText) throw new Error('Page.navigate: ' + nav.errorText);
  await load;
  // A phone opens on the command center (spec 6.4): "Table" shows the rows, and stays shown when the page reloads.
  await until(`!!window.sjCc`);
  if (await js(`window.matchMedia('(max-width: 880px)').matches && !document.getElementById('workbook').classList.contains('cc-table-view')`)) {
    await js(`document.querySelector('[data-cc-table]').click()`);
  }
  return until(live);
};

try {
  browser = await launch(chrome, profile);
  ({ send, js, once } = browser);
  await send('Page.enable'); await send('Runtime.enable');
  // Every document: count it, watch the stream open, and keep the no-key welcome closed (a person
  // who dismissed it) so it covers nothing.
  await send('Page.addScriptToEvaluateOnNewDocument', { source: `(() => {
    try { localStorage.setItem('sj-onboard-dismissed', '1'); sessionStorage.setItem('sj-test-loads', String(+sessionStorage.getItem('sj-test-loads') + 1)); } catch (e) {}
    window.__open = 0; const O = window.EventSource; if (!O) return;
    window.EventSource = function (u, o) { const e = new O(u, o); e.addEventListener('open', () => { window.__open++; }); return e; };
    window.EventSource.prototype = O.prototype; })();` });

  // Desktop.
  await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
  const d = out.desktop;
  await record(d, 'planning', await open(desktopId));
  await play('d-planned');
  await record(d, 'planned', await until(`${names(7)} && ${live}`));
  await play('d-rows');
  await record(d, 'rows', await until(rows(5)));
  await play('d-filled');
  await record(d, 'filled', await until(`[...document.querySelectorAll('#wb-rows tr:not(.ghost) td')].some(c => c.textContent === '4.9')`));
  await play('d-cut');
  await record(d, 'cut', await until(`document.getElementById('wb-cut-n').textContent.trim() === '2' && ${rows(3)}`));
  await play('d-qualifiers');
  await record(d, 'qualifiers', await until(`${names(9)} && ${live}`));
  // The person adds a column while the pass runs, in the Columns pane (spec item 21): Apply this change, From the next pass.
  await js(`document.querySelector('#wb-chips [data-cmd="columns"]').click()`);
  await until(`!!document.querySelector('#details-pane form[data-col-pane][hx-post] input[name=name]') && ${settled}`);
  await js(`(() => { const f = document.querySelector('#details-pane form[data-col-pane]'); f.querySelector('input[name=name]').value = 'Languages'; f.querySelector('button[value=add]').click(); })()`);
  const asked = await until(`!!document.querySelector('#sj-apply [data-apply-ok]') && ${settled}`);
  if (asked) await js(`document.querySelector('#sj-apply [data-apply-ok]').click()`);
  // The header the answer swapped in has a new signature: the page renders again (its rows too), the Columns pane open
  // again on it (#details=columns); closed, the grid is in view.
  const back = asked && await until(`${names(10)} && ${live} && ${reloaded(d)}`);
  if (back) {
    await until(`!!window.sjDetails && window.sjDetails.current() === 'columns'`, 10000);
    await js(`(() => { window.sjDetails.close(); return true; })()`);
    await until(`document.getElementById('details').hidden`, 5000);
  }
  await record(d, 'added', back);
  await play('d-more');
  await record(d, 'more', await until(rows(6)));
  await play('d-state');
  await record(d, 'state', await until(`!!document.querySelector('#wb-state[data-credits="120"]')`));
  await play('d-cleared');
  await record(d, 'cleared', await until(`${rows(0)} && ${live} && ${reloaded(d)}`));
  await play('d-again');
  await record(d, 'again', await until(rows(2)));
  await play('d-ended');
  await record(d, 'ended', await until(`document.getElementById('wb-state').getAttribute('data-status') === 'done'`));

  // Phone: the same search's life, shorter.
  await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
  const p = out.phone;
  await record(p, 'planning', await open(phoneId));
  await play('p-planned');
  await record(p, 'planned', await until(`${names(7)} && ${live}`));
  await play('p-rows');
  await record(p, 'rows', await until(rows(5)));
  await play('p-qualifiers');
  await record(p, 'qualifiers', await until(`${names(9)} && ${live}`));
  await play('p-ended');
  await record(p, 'ended', await until(`document.getElementById('wb-state').getAttribute('data-status') === 'done'`));
} catch (e) { out.error = String(e && e.stack || e); }
console.log(JSON.stringify(out));
if (browser) await browser.close();
process.exit(0);
