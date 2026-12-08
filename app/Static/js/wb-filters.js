// The workbook's row views (spec item 15): Found (every row not cut, the rows the person restored among them), Confirmed and
// Partly confirmed (its level: RowConfirmation, a partly confirmed row has data-level="partly"; both show while a row is partly
// confirmed, Found being both otherwise) and Cut, one at a time, plus Complete only with any of them. Every row is on the page,
// cut ones too, so a view only shows or hides rows: nothing reloads, and a mark updates its row in place. The counts come from
// the rows on the page.
// - Reads: sj:rows on #workbook (workbook.js, rows added, changed or removed: {rows}), sj:state (the state regions came again),
//   sj:only on #workbook (cc.js, an answer's filter: {match: a test of a row, or null}; it answers in the same detail with
//   shown and of, its rows among the Found ones).
// - Says: #workbook[data-view-now] and sj:view on #workbook ({view, completeOnly}).
// The views are a radio group (one tab stop, the arrow keys move the choice); Complete only is a toggle (aria-pressed).
// A view picked shows a screen of rows at once and the rest a frame at a time (#wb-rows is aria-busy meanwhile): the browser
// lays out each row it shows, which for 2,000 rows would hold the page for a few hundred ms.
const root = document.getElementById('workbook');
const bar = root && root.querySelector('.wb-filters');

const partly = (tr) => tr.getAttribute('data-level') === 'partly';
const IN = {
  found: (tr) => !tr.classList.contains('cut'),
  confirmed: (tr) => !tr.classList.contains('cut') && !partly(tr),
  partly: (tr) => !tr.classList.contains('cut') && partly(tr),
  cut: (tr) => tr.classList.contains('cut'),
};
// The bulk marks each view offers, by the bulk form's button values: Restore puts rows back locked (mark=restore) and asks no
// reason; Cut selected asks why once its cut is saved (workbook.js).
const BULK = { found: ['cut'], confirmed: ['cut'], partly: ['cut'], cut: ['restore'] };

const FIRST = 120;   // rows shown at once: more than a screen
const CHUNK = 300;   // then this many a frame

let view = IN[root?.getAttribute('data-view')] ? root.getAttribute('data-view') : 'found';
let completeOnly = false;
let only = null;     // an answer's filter over the Found rows, until a view is picked
let reveal = 0;

const radios = () => [...bar.querySelectorAll('[role="radio"][data-view]')];
// The tabs scroll sideways (a phone) when they need more than the width: the chosen one is kept in view, and an edge with
// more tabs past it fades (.wb-tabs[data-more]: start, end or both).
const tabs = bar && bar.querySelector('.wb-tabs');
const rows = () => [...document.querySelectorAll('#wb-rows tr[data-row-id]')];
const fmt = (n) => Number(n).toLocaleString('en-US');
const active = () => document.getElementById('wb-state')?.getAttribute('data-active') === '1';

// A row asked why it was marked (workbook.js's picker, .why-open) stays in view until the question is answered.
function shows(tr) {
  if (tr.classList.contains('why-open')) return true;
  return IN[view](tr) && (!completeOnly || tr.getAttribute('data-complete') === '1') && (!only || only(tr));
}

// Rows that changed: to their view at once (a few at a time).
function apply(list) {
  for (const tr of list) {
    const hide = !shows(tr);
    if (tr.hidden !== hide) tr.hidden = hide;
  }
}

// Every row to its view: the ones leaving go at once; of the ones coming, a screen first (the grid back at its top when the
// person changed the view), then the rest a frame at a time.
function applyAll(top) {
  cancelAnimationFrame(reveal);
  const body = document.getElementById('wb-rows');
  const coming = [];
  for (const tr of rows()) {
    if (!shows(tr)) { if (!tr.hidden) tr.hidden = true; } else if (tr.hidden) coming.push(tr);
  }
  const box = document.getElementById('wb-gridbox');
  if (top && box) box.scrollTop = 0;
  let at = 0;
  const step = (n) => {
    for (const end = Math.min(coming.length, at + n); at < end; at++) if (shows(coming[at])) coming[at].hidden = false;
    if (at < coming.length) { body?.setAttribute('aria-busy', 'true'); reveal = requestAnimationFrame(() => step(CHUNK)); } else body?.removeAttribute('aria-busy');
  };
  step(FIRST);
}

function counts() {
  const n = { found: 0, confirmed: 0, partly: 0, cut: 0 };
  for (const tr of rows()) for (const v in IN) if (IN[v](tr)) n[v]++;
  for (const v in n) bar.querySelectorAll(`[data-view-n="${v}"]`).forEach((el) => { el.textContent = fmt(n[v]); });
  // Confirmed and Partly confirmed: shown only while a row is partly confirmed (Found is both otherwise), or while one is the view.
  for (const v of ['confirmed', 'partly']) {
    const b = bar.querySelector(`[data-view="${v}"]`);
    if (b) b.hidden = n.partly === 0 && view !== v;
  }
  // A partly confirmed row has a third mark (Confirm): its column widens while such a row can show (sj.css).
  root.toggleAttribute('data-has-partly', n.partly > 0);
}

// The view's line when no row is in it. Found while the search runs has its placeholder rows instead; an answer's filter has
// its own line (cc.js).
function empty() {
  const el = document.getElementById('wb-view-empty');
  if (!el) return;
  const none = !rows().some(shows);
  const on = none && !only && (view !== 'found' || completeOnly || !active());
  el.textContent = on ? el.getAttribute(completeOnly ? 'data-complete' : 'data-' + view) || '' : '';
  el.hidden = !on;
}

function bulk() {
  document.querySelectorAll('#wb-bulk button[name="mark"]').forEach((b) => { b.hidden = !BULK[view].includes(b.value); });
}

function said() {
  root.setAttribute('data-view-now', view);
  root.dispatchEvent(new CustomEvent('sj:view', { bubbles: true, detail: { view, completeOnly } }));
}

// A choice picked in one view is never sent from another: the ticks go when the view changes, and from a row that leaves it.
function unpick(hiddenOnly) {
  const picked = [...document.querySelectorAll('#wb-rows td.rh .pick:checked')].filter((p) => !hiddenOnly || p.closest('tr').hidden);
  picked.forEach((p) => { p.checked = false; });
  if (picked.length) picked[0].dispatchEvent(new Event('change', { bubbles: true }));
}

function edges() {
  if (!tabs) return;
  const more = [];
  if (tabs.scrollLeft > 1) more.push('start');
  if (tabs.scrollLeft + tabs.clientWidth < tabs.scrollWidth - 1) more.push('end');
  if (tabs.getAttribute('data-more') !== more.join(' ')) tabs.setAttribute('data-more', more.join(' '));
}

function keepInView() {
  const r = radios().find((b) => b.getAttribute('aria-checked') === 'true');
  if (!tabs || !r || tabs.scrollWidth <= tabs.clientWidth) { edges(); return; }
  const box = tabs.getBoundingClientRect();
  const at = r.getBoundingClientRect();
  if (at.left < box.left) tabs.scrollLeft -= box.left - at.left + 28;
  else if (at.right > box.right) tabs.scrollLeft += at.right - box.right + 28;
  edges();
}

function choose(next, focus) {
  if (next !== view) unpick();
  view = next;
  only = null;
  for (const r of radios()) {
    const on = r.getAttribute('data-view') === view;
    r.setAttribute('aria-checked', String(on));
    r.tabIndex = on ? 0 : -1;
    if (on && focus) r.focus({ preventScroll: true });
  }
  keepInView();
}

function refresh(top) {
  applyAll(top);
  counts();
  empty();
  bulk();
  said();
}

function setView(next, focus) {
  if (!IN[next]) return;
  choose(next, focus);
  refresh(true);
}

function setCompleteOnly(on) {
  completeOnly = on;
  only = null;
  bar.querySelector('[data-complete-only]')?.setAttribute('aria-pressed', String(on));
  unpick();
  refresh(true);
}

// An answer's filter (cc.js): its rows among the Found ones, Complete only off; null puts Found back. Answered in the detail.
function onlyThese(ask) {
  choose('found', false);
  completeOnly = false;
  bar.querySelector('[data-complete-only]')?.setAttribute('aria-pressed', 'false');
  unpick();
  only = typeof ask.match === 'function' ? ask.match : null;
  if (only) {
    const found = rows().filter(IN.found);
    ask.of = found.length;
    ask.shown = found.filter(only).length;
  }
  refresh(true);
}

if (root && bar) {
  bar.addEventListener('click', (e) => {
    const r = e.target.closest('[role="radio"][data-view]');
    if (r) { setView(r.getAttribute('data-view'), false); return; }
    if (e.target.closest('[data-complete-only]')) setCompleteOnly(!completeOnly);
  });
  bar.addEventListener('keydown', (e) => {
    const r = e.target.closest('[role="radio"][data-view]');
    if (!r) return;
    const shown = radios().filter((b) => !b.hidden);
    const at = shown.indexOf(r);
    const to = { ArrowRight: at + 1, ArrowDown: at + 1, ArrowLeft: at - 1, ArrowUp: at - 1, Home: 0, End: shown.length - 1 }[e.key];
    if (to === undefined || !shown.length) return;
    e.preventDefault();
    setView(shown[(to + shown.length) % shown.length].getAttribute('data-view'), true);
  });
  root.addEventListener('sj:rows', (e) => {
    apply((e.detail && e.detail.rows) || []);
    unpick(true);
    counts();
    empty();
  });
  root.addEventListener('sj:only', (e) => onlyThese(e.detail || {}));
  document.addEventListener('sj:state', () => { counts(); empty(); });
  tabs?.addEventListener('scroll', edges, { passive: true });
  window.addEventListener('resize', edges);
  choose(view, false);
  refresh(false);
}
