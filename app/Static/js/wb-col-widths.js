// Column widths on the workbook's grid (spec item 16): a handle on each header's end edge, dragged with any pointer or moved
// with the arrow keys (16 px a press, 64 with Shift); a double click fits the column to its widest value. The widths are the
// person's for this search: applied to the table's <col data-col> and its least width (their sum), then saved 400 ms after
// the last move (POST /settings/ui: col_widths_ds and col_widths, ColumnWidths). The header redrawn (a column menu's save)
// gets its handles again. One job, no globals.
const table = document.querySelector('#workbook table.grid[data-col-widths]');
const root = document.getElementById('workbook');

const MIN = 60;
const MAX = 800;
const STEP = 16;
const BIG_STEP = 64;
const SAVE_AFTER = 400;

let widths = {};
try { widths = JSON.parse(table?.getAttribute('data-col-widths') || '{}') || {}; } catch (e) { widths = {}; }
if (Array.isArray(widths)) widths = {};
const byDefault = Number(table?.getAttribute('data-col-default')) || 150;
const base = parseFloat(table?.style.minWidth) || 0;   // the template's least width, every data column at its default
let timer = 0;
let pending = false;

const clamp = (px) => Math.max(MIN, Math.min(MAX, Math.round(px)));
const cols = () => [...table.querySelectorAll('col[data-col]')];
const heads = () => [...document.querySelectorAll('#wb-head tr.names th[data-col]')];
const headOf = (name) => heads().find((th) => th.getAttribute('data-col') === name);
const shownWidth = (name) => Math.round(headOf(name)?.getBoundingClientRect().width || byDefault);

function apply() {
  let least = base;
  for (const col of cols()) {
    const w = widths[col.getAttribute('data-col')];
    col.style.width = w ? w + 'px' : '';
    if (w) least += w - byDefault;
  }
  table.style.minWidth = Math.round(least) + 'px';
  for (const th of heads()) th.querySelector('.wb-colsize')?.setAttribute('aria-valuenow', String(shownWidth(th.getAttribute('data-col'))));
}

function save() {
  clearTimeout(timer);
  timer = 0;
  if (!pending) return;
  pending = false;
  const body = new URLSearchParams();
  body.set('col_widths_ds', root.getAttribute('data-dataset') || '');
  body.set('col_widths', JSON.stringify(widths));
  const type = { 'Content-Type': 'application/x-www-form-urlencoded' };
  const headers = window.sjCsrfHeaders ? window.sjCsrfHeaders(type) : type;
  fetch('/settings/ui', { method: 'POST', headers, body: body.toString(), credentials: 'same-origin', keepalive: true }).catch(() => {});
}

function setWidth(name, px) {
  widths[name] = clamp(px);
  apply();
  pending = true;
  clearTimeout(timer);
  timer = setTimeout(save, SAVE_AFTER);
}

// The widest value of the column on the page (its header's name too), as the column's width. Measured with the column at its
// least width, where a value wider than its cell overflows it (a cell's scrollWidth never reads under its own width).
function fit(name) {
  const th = headOf(name);
  if (!th) return;
  const at = [...th.parentElement.children].indexOf(th);
  widths[name] = MIN;
  apply();
  let widest = (th.querySelector('.hdn')?.scrollWidth || 0) + 48;   // the name, its menu mark, the cell's padding and the handle
  for (const tr of document.querySelectorAll('#wb-rows tr[data-row-id]:not([hidden])')) {
    const td = tr.children[at];
    if (td && td.scrollWidth > widest) widest = td.scrollWidth;
  }
  setWidth(name, widest + 2);
}

// The width a handle says is the one on screen, whenever it moves (the table shown on a phone, the window resized).
const sizes = window.ResizeObserver ? new ResizeObserver((seen) => {
  for (const { target } of seen) target.querySelector('.wb-colsize')?.setAttribute('aria-valuenow', String(Math.round(target.getBoundingClientRect().width)));
}) : null;

function handles() {
  for (const th of heads()) {
    if (th.querySelector('.wb-colsize')) continue;
    sizes?.observe(th);
    const name = th.getAttribute('data-col');
    const label = th.querySelector('.hdn')?.textContent.trim() || name;
    const h = document.createElement('span');
    h.className = 'wb-colsize';
    h.setAttribute('role', 'separator');
    h.setAttribute('aria-orientation', 'vertical');
    h.tabIndex = 0;
    h.setAttribute('aria-label', `Resize the ${label} column`);
    h.setAttribute('aria-valuemin', String(MIN));
    h.setAttribute('aria-valuemax', String(MAX));
    h.title = 'Drag to resize. Double-click to fit.';
    th.appendChild(h);
  }
  apply();
}

function onPointerDown(e) {
  const h = e.target.closest('.wb-colsize');
  if (!h || e.button > 0) return;
  e.preventDefault();
  const name = h.parentElement.getAttribute('data-col');
  const start = { x: e.clientX, w: shownWidth(name) };
  h.focus({ preventScroll: true });
  h.setPointerCapture(e.pointerId);
  table.classList.add('is-resizing');
  const move = (ev) => setWidth(name, start.w + (ev.clientX - start.x));
  const end = () => {
    h.removeEventListener('pointermove', move);
    h.removeEventListener('pointerup', end);
    h.removeEventListener('pointercancel', end);
    table.classList.remove('is-resizing');
  };
  h.addEventListener('pointermove', move);
  h.addEventListener('pointerup', end);
  h.addEventListener('pointercancel', end);
}

function onKeyDown(e) {
  const h = e.target.closest && e.target.closest('.wb-colsize');
  const dir = { ArrowRight: 1, ArrowLeft: -1 }[e.key];
  if (!h || !dir) return;
  e.preventDefault();
  e.stopPropagation();   // the grid's own arrow keys move the cell selection
  const name = h.parentElement.getAttribute('data-col');
  setWidth(name, (widths[name] || shownWidth(name)) + dir * (e.shiftKey ? BIG_STEP : STEP));
}

if (table && root) {
  const head = document.getElementById('wb-head');
  head.addEventListener('pointerdown', onPointerDown);
  head.addEventListener('keydown', onKeyDown);
  head.addEventListener('dblclick', (e) => {
    const h = e.target.closest('.wb-colsize');
    if (h) fit(h.parentElement.getAttribute('data-col'));
  });
  document.body.addEventListener('htmx:afterSettle', (e) => { if (e.target && e.target.id === 'wb-head') handles(); });
  window.addEventListener('pagehide', save);
  handles();
}
