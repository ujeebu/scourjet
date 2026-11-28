// The Changes view (_details_changes.tpl.php; the parked refresh_core): one status at a time (Changed, New, Missing,
// Unconfirmed: a radio group, one tab stop, the arrow keys move the choice), a name filter once there are many rows, and at
// most data-cap rows of the status shown, the rest behind Show more. The pane is loaded again each time it is shown, so this
// keeps no state of its own beyond the pane: every listener is on the document.
const panes = () => document.querySelectorAll('[data-changes]');

function show(pane) {
  const view = pane.querySelector('[data-chg][aria-checked="true"]')?.getAttribute('data-chg') || 'changed';
  const find = (pane.querySelector('[data-chg-find]')?.value || '').trim().toLowerCase();
  const cap = Number(pane.getAttribute('data-shown') || pane.getAttribute('data-cap') || 50);
  let matching = 0;
  for (const row of pane.querySelectorAll('.chg-rows > [data-status]')) {
    const fits = row.getAttribute('data-status') === view && (find === '' || (row.getAttribute('data-name') || '').includes(find));
    if (fits) matching++;
    const hide = !fits || matching > cap;
    if (row.hidden !== hide) row.hidden = hide;
  }
  const none = pane.querySelector('[data-chg-none]');
  if (none) none.hidden = matching > 0;
  const more = pane.querySelector('[data-chg-more]');
  if (more) {
    more.hidden = matching <= cap;
    more.textContent = matching > cap ? `Show ${Math.min(matching - cap, Number(pane.getAttribute('data-cap') || 50)).toLocaleString('en-US')} more` : 'Show more';
  }
}

function pick(pane, radio, focus) {
  for (const r of pane.querySelectorAll('[data-chg]')) {
    const on = r === radio;
    r.setAttribute('aria-checked', on ? 'true' : 'false');
    r.tabIndex = on ? 0 : -1;
  }
  pane.removeAttribute('data-shown');
  if (focus) radio.focus();
  show(pane);
}

document.addEventListener('click', (e) => {
  const radio = e.target.closest?.('[data-changes] [data-chg]');
  if (radio) { pick(radio.closest('[data-changes]'), radio, false); return; }
  const more = e.target.closest?.('[data-changes] [data-chg-more]');
  if (more) {
    const pane = more.closest('[data-changes]');
    const cap = Number(pane.getAttribute('data-cap') || 50);
    pane.setAttribute('data-shown', String(Number(pane.getAttribute('data-shown') || cap) + cap));
    show(pane);
  }
});

document.addEventListener('keydown', (e) => {
  const radio = e.target.closest?.('[data-changes] [data-chg]');
  if (!radio || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(e.key)) return;
  e.preventDefault();
  const pane = radio.closest('[data-changes]');
  const all = [...pane.querySelectorAll('[data-chg]')];
  const i = all.indexOf(radio);
  const next = e.key === 'Home' ? 0 : e.key === 'End' ? all.length - 1 : (i + (e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? -1 : 1) + all.length) % all.length;
  pick(pane, all[next], true);
});

document.addEventListener('input', (e) => {
  const find = e.target.closest?.('[data-changes] [data-chg-find]');
  if (find) {
    const pane = find.closest('[data-changes]');
    pane.removeAttribute('data-shown');
    show(pane);
  }
});

// A pane swapped in by HTMX (the tab shown again, an earlier refresh opened) starts on its own server-rendered view.
document.body?.addEventListener('htmx:afterSettle', () => { for (const p of panes()) { if (!p.hasAttribute('data-ready')) { p.setAttribute('data-ready', '1'); show(p); } } });
