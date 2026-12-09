// The spend figure's popover on the command center's top line (spec item 19; _state/spend.tpl.php). The figure is a
// disclosure button: it shows and hides the details under it, aria-expanded says which. Escape, or a click outside the
// figure and the popover, closes it and puts the focus back on the figure (a click on another control keeps the focus
// there). Each state frame puts the region back (#cc-spend: workbook.js applyState, or htmx out of band, whose settle
// brings the frame's own attributes back a moment later): an open popover stays open across it, and the focus that was on
// the figure goes to the new one. The runs opened in it (and "+N more") stay open across it too, the focus back on the run
// it was on, until the popover closes. A figure too long for three lines shows its first part only (fit). One job, no
// globals: an ES module listening on the document.
const FIG = '#cc-spend .cc-spend__fig';
const KEYED = '#cc-spend-pop details[data-key]';
let open = false;
let focused = false;   // the focus was on the figure or in the popover
const opened = new Set();   // the details opened in the popover, by their data-key (a run, "more")
let focusKey = '';   // the details whose summary the focus was on, '' for the figure or elsewhere in the popover

function parts() {
  const fig = document.querySelector(FIG);
  const pop = document.getElementById('cc-spend-pop');
  return fig && pop ? { fig, pop } : null;
}

// A figure the top line has no room for on one line (a narrow phone), or that would take more than one line, shows its first
// part only; the rest is in the popover's lines and in the button's name.
function lines(el) {
  const tops = [];
  const walk = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
  for (let n = walk.nextNode(); n; n = walk.nextNode()) {
    const r = document.createRange();
    r.selectNodeContents(n);
    for (const x of r.getClientRects()) {
      if (x.width > 0 && !tops.some((t) => Math.abs(t - x.top) < x.height / 2)) tops.push(x.top);
    }
  }
  return tops.length;
}
function fit() {
  const fig = document.querySelector(FIG);
  if (!fig || !fig.querySelector('.cc-spend__more')) return;
  fig.classList.remove('cc-spend__fig--short');
  const line = fig.closest('.cc-top');
  // The figure shrinks first on a full line (its words never wrap): its words then overflow its own box.
  if (fig.scrollWidth > fig.clientWidth + 1 || lines(fig) > 1 || (line && fig.offsetHeight > line.clientHeight)) fig.classList.add('cc-spend__fig--short');
}

// The region as the person left it: open or closed, its runs as they were, the focus where it was, the figure fitted.
function sync() {
  fit();
  const p = parts();
  if (!p) return;
  if (p.fig.getAttribute('aria-expanded') !== String(open)) p.fig.setAttribute('aria-expanded', String(open));
  if (p.pop.hidden === open) p.pop.hidden = !open;
  for (const d of p.pop.querySelectorAll('details[data-key]')) {
    const on = open && opened.has(d.getAttribute('data-key'));
    if (d.open !== on) d.open = on;
  }
  const a = document.activeElement;
  if (focused && (!a || a === document.body)) {
    const back = focusKey ? [...p.pop.querySelectorAll('details[data-key]')].find((d) => d.getAttribute('data-key') === focusKey) : null;
    const s = back ? back.querySelector(':scope > summary') : null;
    (s && s.getClientRects().length > 0 ? s : p.fig).focus({ preventScroll: true });
  }
}

function set(on, focusFigure) {
  open = on;
  if (!on) { opened.clear(); focusKey = ''; }
  sync();
  const p = parts();
  if (focusFigure && p) p.fig.focus({ preventScroll: true });
}

document.addEventListener('click', (e) => {
  const t = e.target;
  if (!(t instanceof Element)) return;
  if (t.closest(FIG)) { set(!open, false); return; }
  if (!open || t.closest('#cc-spend-pop')) return;
  set(false, false);
  // Nowhere to go (the click landed on no control): back on the figure.
  const a = document.activeElement;
  if (!a || a === document.body) { const p = parts(); if (p) p.fig.focus({ preventScroll: true }); }
});

document.addEventListener('keydown', (e) => {
  if (e.key !== 'Escape' || !open) return;
  const a = document.activeElement;
  // The popover's own Escape: with the focus on the figure or in it, or nowhere; another control's Escape is its own.
  if (a && a !== document.body && !a.closest('#cc-spend')) return;
  e.preventDefault();
  set(false, true);
});

// A run (or "+N more") opened or closed by the person: kept as such for the next swap. toggle does not bubble: caught.
document.addEventListener('toggle', (e) => {
  const d = e.target;
  if (!(d instanceof HTMLDetailsElement) || !d.matches(KEYED) || !open) return;
  if (d.open) opened.add(d.getAttribute('data-key')); else opened.delete(d.getAttribute('data-key'));
}, true);

document.addEventListener('focusin', (e) => {
  const t = e.target;
  focused = t instanceof Element && !!t.closest('#cc-spend');
  if (!focused) return;
  const d = t.matches('#cc-spend-pop details[data-key] > summary') ? t.parentElement : null;
  focusKey = d ? d.getAttribute('data-key') : '';
});
// A real blur (the element is still on the page once it is over) ends it; the figure taken away by a swap does not.
document.addEventListener('focusout', (e) => {
  const el = e.target;
  if (!(el instanceof Element) || !el.closest('#cc-spend')) return;
  queueMicrotask(() => {
    if (!el.isConnected) return;
    const a = document.activeElement;
    focused = !!a && a !== document.body && !!a.closest('#cc-spend');
  });
});

// The region put back: by the stream (sj:state follows it), by htmx (afterSettle, after its attribute settle), or by anything
// else that replaces the element (the top line's children change).
document.addEventListener('sj:state', sync);
document.addEventListener('htmx:afterSettle', sync);
const top = document.querySelector('#cc .cc-top');
if (top) new MutationObserver(sync).observe(top, { childList: true });
let raf = 0;
window.addEventListener('resize', () => { if (!raf) raf = requestAnimationFrame(() => { raf = 0; fit(); }); });
fit();
