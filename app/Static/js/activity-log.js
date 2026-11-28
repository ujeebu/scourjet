// Activity's two parts (_details_activity.tpl.php): What happened and Full log. Full log loads the engine's lines when it is
// shown (/details/log, one run's with ?run=), into #act-log, where details.js folds, copies and streams them (sjLogs). A
// run's "Show the log" in the command center opens Activity on Full log for that run (open()); "Show every run" drops the
// filter. One job, no globals but the one entry point the command center calls: an ES module.
let pendingRun = null;   // a run whose log was asked for while Activity was loading (null: none)

const pane = () => document.getElementById('details-pane');

function select(which) {
  const p = pane();
  if (!p) return;
  p.querySelectorAll('.act-switch [role="tab"]').forEach((t) => {
    const on = t.getAttribute('data-act') === which;
    t.setAttribute('aria-selected', String(on));
    t.tabIndex = on ? 0 : -1;
  });
  const what = p.querySelector('#act-what');
  const log = p.querySelector('#act-log');
  if (what) what.hidden = which !== 'what';
  if (log) log.hidden = which !== 'log';
}

// The log of one run ('' for every run) into #act-log, once per filter.
function load(run) {
  const box = pane() && pane().querySelector('#act-log');
  if (!box) return;
  const lines = box.querySelector('[data-act-lines]');
  const only = box.querySelector('[data-act-only]');
  if (box.getAttribute('data-shown-run') === run && lines.querySelector('.logtab')) return;
  box.setAttribute('data-shown-run', run);
  if (only) {
    only.hidden = run === '';
    const label = only.querySelector('[data-act-only-label]');
    const n = document.querySelector('#cc-feed .cc-run[data-run-id="' + (window.CSS && CSS.escape ? CSS.escape(run) : run) + '"]');
    if (label) label.textContent = n ? 'Run ' + n.getAttribute('data-run-n') + ' only.' : 'One run only.';
  }
  lines.innerHTML = '<p class="pane-loading"><span class="spin" aria-hidden="true"></span>Loading…</p>';
  const url = box.getAttribute('data-log-url') + (run !== '' ? '?run=' + encodeURIComponent(run) : '');
  fetch(url, { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
    .then((r) => (r.ok ? r.text() : Promise.reject(new Error(String(r.status)))))
    .then((html) => {
      lines.innerHTML = html;
      if (window.htmx) window.htmx.process(lines);
      if (window.sjLogs && window.sjLogs.wire) window.sjLogs.wire(box);
      const p = pane();
      if (p) p.scrollTop = p.scrollHeight;   // the newest line is at the bottom
    }, () => {
      box.removeAttribute('data-shown-run');
      lines.innerHTML = '<p class="msg err" role="alert">The log could not be loaded. Show Full log again to try once more.</p>';
    });
}

function showLog(run) {
  select('log');
  load(run);
}

document.addEventListener('click', (e) => {
  const t = e.target;
  if (!t || !t.closest) return;
  const tab = t.closest('.act-switch [data-act]');
  if (tab) {
    e.preventDefault();
    if (tab.getAttribute('data-act') === 'log') {
      const box = pane() && pane().querySelector('#act-log');
      showLog(box && box.getAttribute('data-shown-run') !== null ? box.getAttribute('data-shown-run') : '');
    } else {
      select('what');
    }
    return;
  }
  if (t.closest('[data-act-all]')) { e.preventDefault(); load(''); }
});

// Activity's tabs by keyboard: Left and Right move between its two parts.
document.addEventListener('keydown', (e) => {
  const tab = e.target && e.target.closest && e.target.closest('.act-switch [role="tab"]');
  if (!tab || (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight')) return;
  const other = tab.parentElement.querySelector('[role="tab"]:not([data-act="' + tab.getAttribute('data-act') + '"])');
  if (other) { e.preventDefault(); other.focus(); other.click(); }
});

// Activity came into the pane: a run's log asked for meanwhile is shown.
document.addEventListener('htmx:afterSwap', (e) => {
  if (pendingRun === null || !e.target || e.target.id !== 'details-pane' || !e.target.querySelector('#act-log')) return;
  const run = pendingRun;
  pendingRun = null;
  showLog(run);
});

window.sjActivityLog = {
  // Activity's Full log, on one run's lines ('' for every run), from $opener (focus goes back there when the sheet closes).
  open(run, opener) {
    const p = pane();
    const shown = window.sjDetails && window.sjDetails.isOpen() && p && p.querySelector('#act-log');
    if (shown) { showLog(run); return; }
    pendingRun = run;
    if (window.sjDetails) window.sjDetails.open('activity', opener);
  },
};
