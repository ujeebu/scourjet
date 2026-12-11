/* Workbook: the live search screen.
 *
 * Follows GET /datasets/{id}/stream (see SearchStream) while the search is planning or
 * running: appends rows (textContent only, never HTML from cell values), replaces rows that
 * changed in place (row_updates: a merge filled or confirmed fields), drops rows a merge
 * folded into another (rows_removed), swaps the state
 * regions, updates the activity line, and reconnects with its cursors when the server ends
 * a stream that is still live. Also: auto-scroll with "Jump to newest", cell selection with
 * the cell bar, arrow-key navigation, the row-actions toggle, Select mode (a checkbox per row
 * for the bulk marks, its toggle in the sheet's corner), the reason picker after a cut, a row's
 * note (its ✎), marking one cell wrong from the cell bar, and on small screens the
 * bottom dock: Export moves next to the decision strip in a fixed bar that never covers rows.
 *
 * window.sjWorkbook = { connect(), applyState(html) }   (The search and row actions swap
 * #wb-state via HTMX, with marked rows out of band; this file picks the change up on
 * htmx:afterSettle and reconnects when the search goes live, or once when a view's change says
 * rows changed: sj:rows-changed.) Every row is on the page, cut
 * ones too: the row views (wb-filters.js) show or hide them, told by sj:rows on #workbook
 * ({rows}) whenever rows are added, changed or removed.
 */
(function () {
  'use strict';

  var root = document.getElementById('workbook');
  if (!root) return;

  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var cursor = {
    rows: parseInt(root.getAttribute('data-rows-after'), 10) || 0,
    rev: parseInt(root.getAttribute('data-rev-after'), 10) || 0,
    events: parseInt(root.getAttribute('data-events-after'), 10),
    run: root.getAttribute('data-events-run') || ''
  };
  if (isNaN(cursor.events)) cursor.events = -1;
  var streamUrl = root.getAttribute('data-stream');
  // ?pass={runId}: the grid shows one pass's rows only, so streamed rows are not appended.
  var onPass = root.hasAttribute('data-pass');
  var nextRow = parseInt(root.getAttribute('data-next-row'), 10) || 2;
  var es = null, retry = 0, retryTimer = null;
  var follow = true, selected = null, known = '', selecting = false;

  function $(id) { return document.getElementById(id); }
  function stateEl() { return $('wb-state'); }
  function isActive() { var s = stateEl(); return !!s && s.getAttribute('data-active') === '1'; }
  function status() { var s = stateEl(); return s ? s.getAttribute('data-status') : ''; }

  function letter(i) {
    var s = '';
    for (var n = i + 1; n > 0; n = Math.floor((n - 1) / 26)) s = String.fromCharCode(65 + (n - 1) % 26) + s;
    return s;
  }
  function fmt(n) { return Number(n || 0).toLocaleString('en-US'); }

  // ---- grid rows ----
  function td(text, cls) {
    var c = document.createElement('td');
    if (!text) { c.className = (cls ? cls + ' ' : '') + 'miss'; c.textContent = ''; c.setAttribute('aria-label', 'missing'); return c; }
    if (cls) c.className = cls;
    c.dir = 'auto';
    c.title = text.length > 500 ? text.slice(0, 500) : text;
    c.textContent = text;
    return c;
  }

  // Same as _row_note.tpl.php: the row's ✎, pressed (filled) while it has a note, its words in data-note and its tooltip.
  var NOTE_LABEL = 'Note about this row';
  function noteButton(row) {
    var b = document.createElement('button'), note = row.note || '';
    b.type = 'button'; b.id = 'rn-' + row.id; b.className = 'rnote'; b.setAttribute('data-row-note', '');
    b.setAttribute('aria-label', NOTE_LABEL); b.title = note || NOTE_LABEL;
    b.setAttribute('aria-pressed', String(!!note));
    if (note) b.setAttribute('data-note', note);
    b.appendChild(icon(['M10.6 2.9a1.7 1.7 0 0 1 2.5 2.5L5.6 12.9l-3.1.6.6-3.1z', 'm9.4 4.1 2.5 2.5']));
    return b;
  }
  // An icon as the page's own are drawn (16 by 16, a 1.7 stroke in the text's color), hidden from screen readers.
  function icon(paths) {
    var NS = 'http://www.w3.org/2000/svg', svg = document.createElementNS(NS, 'svg');
    svg.setAttribute('viewBox', '0 0 16 16'); svg.setAttribute('fill', 'none'); svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.7'); svg.setAttribute('stroke-linecap', 'round'); svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    paths.forEach(function (d) { var p = document.createElementNS(NS, 'path'); p.setAttribute('d', d); svg.appendChild(p); });
    return svg;
  }

  // Same as _row_acts.tpl.php: Cut on a row, Restore in its place on a cut one (the row back, locked: mark=restore), Confirm
  // beside Cut on a partly confirmed one (the person vouches for it: mark=restore). No Keep: a row is kept by default.
  function markButton(row, mark, label, glyph, pressed) {
    var b = document.createElement('button');
    b.type = 'button'; b.title = label; b.setAttribute('aria-label', label); b.textContent = glyph;
    if (pressed !== undefined) b.setAttribute('aria-pressed', String(pressed));
    b.setAttribute('hx-post', '/datasets/' + encodeURIComponent(root.getAttribute('data-dataset')) + '/rows/mark');
    b.setAttribute('hx-vals', JSON.stringify({ 'ids[]': row.id, mark: mark }));
    b.setAttribute('hx-target', '#wb-state');
    b.setAttribute('hx-swap', 'outerHTML');
    return b;
  }

  // num: keep this row number (an in-place update); otherwise the next one, with the arrival flash.
  function rowEl(row, num) {
    var tr = document.createElement('tr');
    tr.id = 'r-' + row.id;
    tr.setAttribute('data-row-id', row.id);
    tr.setAttribute('data-complete', row.complete ? '1' : '0');
    tr.setAttribute('data-source-url', row.source_url || '');
    tr.setAttribute('data-source-host', row.source_host || '');
    tr.setAttribute('data-cell-sources', JSON.stringify(row.cell_sources || []));
    if (row.cell_flags) tr.setAttribute('data-cell-flags', JSON.stringify(row.cell_flags));
    if (row.reason) tr.setAttribute('data-reason', row.reason);
    // A partly confirmed row (RowConfirmation): its level for the row views, each cell's reason for the cell bar (as _grid_row.tpl.php).
    var partly = row.level === 'partly' && row.state !== 'cut';
    if (partly) { tr.setAttribute('data-level', 'partly'); tr.setAttribute('data-cell-unc', JSON.stringify(row.unconfirmed || [])); }
    if (row.evidence && row.evidence.quote) tr.setAttribute('data-evidence', row.evidence.quote);
    if (row.code) tr.setAttribute('data-code', row.code);
    if (row.cell_marks) tr.setAttribute('data-cell-marks', JSON.stringify(row.cell_marks));
    if (row.cell_hist) tr.setAttribute('data-cell-hist', JSON.stringify(row.cell_hist));
    if (row.state === 'kept') tr.classList.add('kept');
    if (row.state === 'cut') tr.classList.add('cut');
    if (num === undefined && !reduce) tr.classList.add('fresh');
    var rh = document.createElement('td'); rh.className = 'rh'; rh.textContent = num === undefined ? String(nextRow++) : num;
    if (row.reason) rh.title = 'Why: ' + row.reason;
    else if (partly) rh.title = 'Partly confirmed. ' + (row.unconfirmed_said || '');
    tr.appendChild(rh);
    // Why a cut row was cut, its own column, shown in the Cut view only (as _grid_row.tpl.php).
    var why = document.createElement('td'); why.className = 'why'; why.dir = 'auto';
    if (row.state === 'cut') why.textContent = row.reason || 'No reason recorded';
    tr.appendChild(why);
    (row.cells || []).forEach(function (v, i) {
      // A marked cell shows the marked value struck through: it is out of the row.
      var m = row.cell_marks && row.cell_marks[i], text = String(v == null ? '' : v);
      if (m && !text) text = String(m.v || '');
      var c = td(text);
      var unc = !m && partly && row.unconfirmed ? row.unconfirmed[i] : null;
      if (m) {
        c.classList.add('mk');
        if (c.classList.contains('miss')) c.setAttribute('aria-label', 'missing, marked wrong');
        else c.title = 'Marked wrong, left out: ' + c.title;
      } else if (unc) {
        // A value not confirmed: a small mark before it, its reason on hover and in the cell bar.
        c.classList.add('unc');
        if (c.classList.contains('miss')) { c.setAttribute('aria-label', 'missing. ' + unc); c.title = unc; } else c.title = c.title + '\n' + unc;
      }
      tr.appendChild(c);
    });
    if (row.sources != null) { var ns = document.createElement('td'); ns.className = 'nsrc'; ns.textContent = String(row.sources); tr.appendChild(ns); }
    tr.appendChild(td(row.source_host || '', 'src'));
    var act = document.createElement('td'); act.className = 'act';
    var ra = document.createElement('span'); ra.className = 'ra';
    ra.appendChild(noteButton(row));
    if (row.state === 'cut') ra.appendChild(markButton(row, 'restore', 'Restore', '↺'));
    else if (partly) ra.appendChild(markButton(row, 'restore', 'Confirm', '✓'));
    if (row.state !== 'cut') ra.appendChild(markButton(row, 'cut', 'Cut', '✕', false));
    act.appendChild(ra); tr.appendChild(act);
    if (selecting) addPick(tr);
    return tr;
  }

  function ghosts(on) {
    var body = $('wb-rows'); if (!body) return;
    Array.prototype.slice.call(body.querySelectorAll('tr.ghost')).forEach(function (g) { g.remove(); });
    if (!on || onPass) return;
    var cols = body.closest('table').querySelectorAll('thead tr.names th').length;
    for (var k = 0; k < 3; k++) {
      var g = document.createElement('tr'); g.className = 'ghost'; g.setAttribute('aria-hidden', 'true');
      for (var c = 0; c < cols; c++) {
        var cell = document.createElement('td');
        if (c === 0) { cell.className = 'rh'; cell.textContent = String(nextRow + k); }
        if (c === 1) cell.className = 'why';   // the Cut view's reason column: hidden with it elsewhere
        g.appendChild(cell);
      }
      body.appendChild(g);
    }
  }

  function addRows(rows) {
    cursor.rows += rows.length;
    var body = $('wb-rows');
    if (!body) { if (rows.length) location.reload(); return; }   // zero card shown: let the server re-render
    if (onPass) return;
    var added = 0, addedConfirmed = 0, inserted = [];
    rows.forEach(function (row) {
      if (body.querySelector('tr[data-row-id="' + cssEscape(row.id) + '"]')) return;
      var tr = body.insertBefore(rowEl(row), body.querySelector('tr.ghost'));
      inserted.push(tr);
      if (row.state !== 'cut') added++;   // a cut row is no result: not counted as found
      if (confirmedTr(tr)) addedConfirmed++;
    });
    if (inserted.length) rowsChanged(inserted);
    if (!added) return;
    var countEl = $('wb-count');
    if (countEl) setCount(countEl, readCount(countEl) + added);
    bumpConfirmed(addedConfirmed);
    var done = body.querySelectorAll('tr[data-complete="1"]:not(.cut)').length;
    if ($('wb-complete')) $('wb-complete').textContent = fmt(done);
    ghosts(isActive());
    var box = $('wb-gridbox');
    if (follow && box) { box.scrollTop = box.scrollHeight; } else if ($('wb-jump')) { $('wb-jump').hidden = false; }
  }

  // Rows already on the grid that changed in place. The row keeps its number, selection, open
  // actions and Select-mode tick; cells that gained a value flash.
  // A row whose "Why?" box is open is left alone so the typing isn't lost.
  function updateRows(rows) {
    var body = $('wb-rows'); if (!body) return;
    var changed = [];
    rows.forEach(function (row) {
      var old = body.querySelector('tr[data-row-id="' + cssEscape(row.id) + '"]');
      if (!old || old.classList.contains('why-open')) return;
      var rh = old.querySelector('td.rh'), num = rh ? (rh.querySelector('.rn') || rh).textContent : '';
      var tr = rowEl(row, num);
      var before = dataCells(old), after = dataCells(tr);
      if (!reduce) after.forEach(function (c, i) {
        if (before[i] && before[i].classList.contains('miss') && !c.classList.contains('miss')) c.classList.add('gained');
      });
      var picked = old.querySelector('td.rh .pick:checked');
      var col = selected && selected.parentElement === old ? before.indexOf(selected) : -1;
      if (!onPass) bumpConfirmed((confirmedTr(tr) ? 1 : 0) - (confirmedTr(old) ? 1 : 0));   // confirmed by a pass end since, or cut
      old.replaceWith(tr);
      changed.push(tr);
      if (picked) { var p = tr.querySelector('td.rh .pick'); if (p) p.checked = true; }
      if (col >= 0) select(after[col], true);
    });
    var done = body.querySelectorAll('tr[data-complete="1"]:not(.cut)').length;
    if (!onPass && $('wb-complete')) $('wb-complete').textContent = fmt(done);
    rowsChanged(changed);
  }

  // Rows a merge folded into another row (which comes as a row update): they leave the grid.
  // The row-count cursor is unchanged (a removed row keeps its place in the arrival order).
  function removeRows(ids) {
    var body = $('wb-rows'); if (!body) return;
    var gone = 0, goneConfirmed = 0;
    ids.forEach(function (id) {
      var tr = body.querySelector('tr[data-row-id="' + cssEscape(id) + '"]');
      if (!tr) return;
      if (selected && selected.parentElement === tr) selected = null;
      if (!tr.classList.contains('cut')) gone++;
      if (confirmedTr(tr)) goneConfirmed++;
      tr.remove();
    });
    rowsChanged([]);
    if (!gone || onPass) return;
    var countEl = $('wb-count');
    if (countEl) setCount(countEl, Math.max(0, readCount(countEl) - gone));
    bumpConfirmed(-goneConfirmed);
    var done = body.querySelectorAll('tr[data-complete="1"]:not(.cut)').length;
    if ($('wb-complete')) $('wb-complete').textContent = fmt(done);
  }

  function setCount(el, n) {
    if (!el) return;
    el.textContent = fmt(n);
    // "33 rows · 8 confirmed" (_state.tpl.php): the noun follows the count, and the confirmed part shows once there is a row.
    if (el.id === 'wb-count') {
      if ($('wb-count-noun')) $('wb-count-noun').textContent = n === 1 ? 'row' : 'rows';
      if ($('wb-conf')) $('wb-conf').hidden = n === 0;
      sayConfirmed();
    }
  }
  // "· 8 confirmed", or "· all confirmed" when every row in the table is: the figure is data-n's.
  function sayConfirmed() {
    var el = $('wb-confirmed');
    if (!el) return;
    var n = parseInt(el.getAttribute('data-n'), 10) || 0;
    el.textContent = n >= readCount($('wb-count')) ? 'all' : fmt(n);
  }
  function readCount(el) { return el ? parseInt(String(el.textContent).replace(/[^0-9]/g, ''), 10) || 0 : 0; }
  // A row in the table and confirmed (RowConfirmation): not cut, no partly confirmed level.
  function confirmedTr(tr) { return !!tr && !tr.classList.contains('cut') && tr.getAttribute('data-level') !== 'partly'; }
  // The confirmed count on the toolbar, moved by the rows the stream adds, changes or takes away (the state's own figure
  // puts it right each time the state comes again).
  function bumpConfirmed(d) {
    var el = $('wb-confirmed');
    if (!el || !d || onPass) return;
    el.setAttribute('data-n', String(Math.max(0, (parseInt(el.getAttribute('data-n'), 10) || 0) + d)));
    sayConfirmed();
  }
  // Rows added, changed or removed: the row views (wb-filters.js) show or hide them and count again.
  // A row built here (added or replaced by the stream) has its Cut or Restore as hx-post buttons: htmx wires them only once it has
  // processed the row, or a click does nothing (a search running: its rows all come this way).
  function rowsChanged(trs) {
    if (window.htmx) trs.forEach(function (tr) { window.htmx.process(tr); });
    // The row views (wb-filters.js) are the table's: a row of the plan card's first look is never shown or hidden by them.
    var grid = trs.filter(function (tr) { return !!tr.closest('#wb-rows'); });
    if (grid.length) root.dispatchEvent(new CustomEvent('sj:rows', { detail: { rows: grid } }));
  }
  // The rows that have the table's actions (_row_acts): the table's, and the plan card's first look's (_look_row).
  var ROWS = '#wb-rows, [data-look-rows]';
  // A row's own element, by its id (the table's r-<id>, the first look's pcs-<id>), else the table's row of $rowId.
  function rowById(trId, rowId) { return (trId && $(trId)) || $('r-' + rowId); }
  // What a box opened on a row stays inside: the table's grid box, else the region the row scrolls in (the command center's feed).
  function boundsOf(tr) {
    var box = tr && !tr.closest('#wb-rows') ? tr.closest('#cc-feed, .pane, .plancard') : null;
    return (box || $('wb-gridbox') || root).getBoundingClientRect();
  }
  function cssEscape(s) { return window.CSS && CSS.escape ? CSS.escape(s) : String(s).replace(/["\\]/g, '\\$&'); }

  // ---- state regions ----
  function syncState(prev) {
    var s = stateEl(); if (!s) return;
    var wb = $('wb');
    var st = s.getAttribute('data-status');
    known = st;
    if (wb) {
      wb.classList.toggle('running', st === 'running');
      wb.classList.toggle('planning', st === 'planning');
      wb.classList.toggle('is-zero', s.getAttribute('data-zero') === '1');
    }
    if ($('wb-complete')) $('wb-complete').textContent = fmt(s.getAttribute('data-complete'));
    ghosts(isActive());
    // Details listens (details.js): a plan waiting for the person's OK opens its card; a shown card follows the state.
    try { document.dispatchEvent(new CustomEvent('sj:state', { detail: { prev: prev || null, status: st } })); } catch (err) { /* old browsers */ }
    if (typeof syncExport === 'function') syncExport();
    if (prev && prev !== st) {
      if (window.sjAnnounce) window.sjAnnounce('Search ' + (s.getAttribute('data-pill') || st));
      // The search on screen just finished or stopped to ask: its notification is written right
      // after, so check the bell now rather than at the next poll.
      if (window.sjNotifyPoll && (st === 'done' || st === 'waiting' || st === 'stopped')) setTimeout(window.sjNotifyPoll, 1500);
      if (s.getAttribute('data-zero') !== '1' && !$('wb-rows') && isActive()) location.reload();
    }
  }

  // Replace each region in the state html with the element of the same id on the page.
  function applyState(html) {
    var prev = status();
    var tpl = document.createElement('template');
    tpl.innerHTML = html;
    Array.prototype.slice.call(tpl.content.children).forEach(function (el) {
      if (!el.id) return;
      el.removeAttribute('hx-swap-oob');
      var cur = $(el.id);
      if (cur) {
        cur.replaceWith(el);
        if (window.htmx) window.htmx.process(el);
      }
    });
    syncState(prev);
  }

  function activity(f) {
    if (f.run) { if (f.run !== cursor.run) cursor.run = f.run; cursor.events = f.seq; }
    if (status() !== 'running') return;
    var a = $('wb-activity'); if (a && f.text) a.textContent = '· ' + f.text;
    if (f.now && window.sjServerNow) window.sjServerNow(f.now);   // the server's clock, for a step's time going (sj.js)
    var u = $('wb-updated');
    if (u && f.ts) {
      var d = new Date(f.ts);
      if (!isNaN(d)) u.textContent = 'updated ' + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }
  }

  // ---- the stream ----
  // The toolbar says when the live stream is (re)connecting, so a quiet grid is never mistaken
  // for a search that found nothing: "Connecting…", then nothing once rows can flow, and
  // "Connection lost. Reconnecting in Ns" with a spinner while it waits to try again.
  var conn = { timer: null };
  function connState(kind, wait) {
    var el = $('wb-conn'); if (!el) return;
    clearTimeout(conn.timer);
    if (kind === 'live' || !isActive()) { el.hidden = true; el.textContent = ''; el.classList.remove('lost'); return; }
    el.textContent = '';
    var sp = document.createElement('span'); sp.className = 'spin'; sp.setAttribute('aria-hidden', 'true');
    el.appendChild(sp);
    el.classList.toggle('lost', kind === 'lost');
    el.appendChild(document.createTextNode(kind === 'lost' ? 'Connection lost. Reconnecting in ' + Math.round(wait / 1000) + 's' : 'Connecting…'));
    // Connecting that takes under a second isn't worth a word.
    if (kind === 'connecting') conn.timer = setTimeout(function () { el.hidden = false; }, 800); else el.hidden = false;
  }
  // The last planning step the page has (PlanningLog): the stream sends the ones after it.
  var planCursor = parseInt(root.getAttribute('data-plan-after'), 10);
  if (isNaN(planCursor)) planCursor = -1;
  function connect() {
    if (es || !streamUrl || !window.EventSource) return;
    clearTimeout(retryTimer);
    connState('connecting');
    // cols: the columns the header shows (its signature). Rows come built from the dataset's columns
    // as they are now, so when those change (the planner wrote this search's columns after the page
    // opened, a pass added some) the stream says reload, and header and rows render again together.
    var letters = document.querySelector('#wb-head tr.letters'), cols = letters ? letters.getAttribute('data-sig') || '' : '';
    var url = streamUrl + '?rows_after=' + cursor.rows + '&rev_after=' + cursor.rev + '&events_after=' + cursor.events
      + (cursor.run ? '&events_run=' + encodeURIComponent(cursor.run) : '') + (cols ? '&cols=' + encodeURIComponent(cols) : '')
      + '&plan_after=' + planCursor;
    es = new EventSource(url);
    var wasLive = false;
    es.onopen = function () { wasLive = true; connState('live'); };
    es.onmessage = function (e) {
      var f;
      wasLive = true;
      connState('live');
      try { f = JSON.parse(e.data); } catch (err) { return; }   // the trailing [DONE] marker
      retry = 0;
      if (typeof f.rev === 'number' && f.rev > cursor.rev) cursor.rev = f.rev;
      if (f.kind === 'rows') { addRows(f.rows || []); if (typeof f.count === 'number') cursor.rows = f.count; }
      else if (f.kind === 'row_updates') updateRows(f.rows || []);
      else if (f.kind === 'rows_removed') removeRows(f.ids || []);
      else if (f.kind === 'state') applyState(f.html || '');
      else if (f.kind === 'activity') {
        activity(f);
        // Details listens (details.js): new Log lines while it is folded or on another tab put a dot on its rail.
        try { document.dispatchEvent(new CustomEvent('sj:activity', { detail: f })); } catch (err) { /* old browsers */ }
      }
      else if (f.kind === 'run_rows') {
        // The run going on: its new rows as the table has them, for its block in the command center (cc.js).
        try { document.dispatchEvent(new CustomEvent('sj:run-rows', { detail: f })); } catch (err) { /* old browsers */ }
      }
      else if (f.kind === 'log') {
        // A planning step (no run yet): the Log adds it under "Planning" (details.js); the cursor goes with it.
        if (f.log && typeof f.log.seq === 'number' && f.log.seq > planCursor) planCursor = f.log.seq;
        try { document.dispatchEvent(new CustomEvent('sj:log', { detail: f.log })); } catch (err) { /* old browsers */ }
      }
      else if (f.kind === 'reload') { close(); location.reload(); }
      else if (f.kind === 'done') {
        close();
        if (f.status === 'planning' || f.status === 'running') retryTimer = setTimeout(connect, 1000); else connState('live');
      }
    };
    es.onerror = function () {
      // Never let EventSource replay from the original cursors; reconnect with ours.
      close();
      if (!isActive()) { connState('live'); return; }
      retry = Math.min(retry + 1, 5);
      // A stream that was live and broke (the server reloaded and cut it) comes back after a second,
      // quietly; a stream that never opened, or a second failure in a row, says "Connection lost".
      if (retry === 1 && wasLive) { connState('connecting'); retryTimer = setTimeout(connect, 1000); return; }
      connState('lost', 1000 * Math.pow(2, retry));
      retryTimer = setTimeout(connect, 1000 * Math.pow(2, retry));
    };
  }
  function close() { if (es) { es.close(); es = null; } }

  // ---- selection and the cell bar ----
  var FLAG_HINTS = {
    possible_premium_relay: 'Relay number: may be a surcharged line that forwards the call, not a direct number.',
    unverified: 'Unverified: not found on the page it was read from. Not counted as filled.',
    unconfirmed_kind: 'Unconfirmed: its own values do not show it is what the request asks for (its topic, specialty or role).',
    no_relation_evidence: 'Unconfirmed: no page read names it a user, buyer or customer of what the request is about.',
    several_places: 'Several places: this value lists several places (a brand\'s branches), not one address.',
    sources_disagree: 'Sources disagree: they give this entry different values here; the one most sources give is shown, every value is kept in its sources.',
    shared_website: 'Shared website: the site gives it to several entries (a group\'s site); this entry\'s own card shows it.',
    shared: 'Shared value: the site gives it to several entries; this entry\'s own card shows it.',
    practice_phone: 'Practice phone: the number of the practice this entry works at, shown on the practice\'s own page.',
    practice_email: 'Practice email: the address of the practice this entry works at, shown on the practice\'s own page.',
    expired: 'Cleared: the terms of the data API it came from keep its data only so many days without a refresh. A refresh reads it again.'
  };
  function dataCells(tr) {
    return Array.prototype.slice.call(tr.children).filter(function (c) { return !c.classList.contains('rh') && !c.classList.contains('why') && !c.classList.contains('act'); });
  }
  function visibleRows() {
    var body = $('wb-rows'); if (!body) return [];
    return Array.prototype.slice.call(body.querySelectorAll('tr:not(.ghost)')).filter(function (r) { return !r.hidden; });
  }

  // quiet: re-select after a row update (no scrolling, no change to following).
  function select(cell, quiet) {
    if (!cell) return;
    if (selected) { selected.classList.remove('sel'); selected.removeAttribute('aria-selected'); }
    selected = cell;
    cell.classList.add('sel'); cell.setAttribute('aria-selected', 'true');
    if (!quiet) unfollow();
    var tr = cell.parentElement;
    var col = dataCells(tr).indexOf(cell);
    var num = (tr.querySelector('td.rh') || {}).textContent || '';
    if ($('wb-ref')) $('wb-ref').textContent = letter(col) + num;
    if ($('wb-val')) $('wb-val').textContent = cell.classList.contains('miss') ? '' : cell.textContent;
    var why = $('wb-why');
    if (why) {
      var reason = tr.getAttribute('data-reason') || '';
      // A value not confirmed (RowConfirmation): its reason in plain words, the cell's own.
      var unc = '';
      if (!reason && tr.getAttribute('data-level') === 'partly') {
        try { unc = (JSON.parse(tr.getAttribute('data-cell-unc') || '[]')[col]) || ''; } catch (err) { unc = ''; }
      }
      // A row named a user of what the request is about: the page's own words, quoted (its evidence).
      var evidence = tr.getAttribute('data-evidence') || '';
      why.textContent = reason ? 'Why: ' + reason : (unc || (evidence ? 'Evidence: \u201c' + evidence + '\u201d' : ''));
      why.hidden = !reason && !unc && !evidence;
      why.classList.toggle('unc', !reason && !!unc);
    }
    syncCellMark(tr, col);
    syncCellHist(tr, col);
    var hint = $('wb-flag');
    if (hint) {
      // A value read with a flag (only flagged sources behind it): named in the cell bar.
      var flags = [];
      try { flags = (JSON.parse(tr.getAttribute('data-cell-flags') || '[]')[col]) || []; } catch (err) { flags = []; }
      var says = flags.map(function (f) {
        if (f === 'shared') return /^(https?:\/\/|www\.)/i.test(cell.textContent.trim()) ? FLAG_HINTS.shared_website : FLAG_HINTS.shared;
        if (f === 'practice') return cell.textContent.indexOf('@') >= 0 ? FLAG_HINTS.practice_email : FLAG_HINTS.practice_phone;
        return FLAG_HINTS[f] || '';
      }).filter(Boolean);
      hint.textContent = says.join(' ');
      hint.title = says.join(' ');
      hint.hidden = !says.length;
    }
    var from = $('wb-from');
    if (from) {
      from.textContent = '';
      var url = tr.getAttribute('data-source-url'), host = tr.getAttribute('data-source-host');
      // Every source of this cell's value: one is shown as its link, several as
      // "host1, host2 (N sources)", N counting hosts as the Sources column does (two pages
      // of one host are one source). None recorded (older rows): the row's first sighting.
      var srcs = [];
      try { srcs = (JSON.parse(tr.getAttribute('data-cell-sources') || '[]')[col]) || []; } catch (err) { srcs = []; }
      // A source whose data API's terms ask its name on its values (a pair's third part): said before its link, or for its host.
      var by = srcs.length === 1 ? (srcs[0][2] || '') : '';
      if (srcs.length === 1) { url = srcs[0][1] || ''; host = srcs[0][0] || ''; }
      if (srcs.length > 1) {
        var hosts = [];
        srcs.forEach(function (s) { var n = s[2] || s[0]; if (n && hosts.indexOf(n) < 0) hosts.push(n); });
        from.textContent = hosts.join(', ') + (hosts.length > 1 ? ' (' + hosts.length + ' sources)' : '');
      } else if (url) {
        if (by) from.appendChild(document.createTextNode(by + ': '));
        var a = document.createElement('a');
        a.href = url; a.target = '_blank'; a.rel = 'noopener noreferrer'; a.textContent = url;
        from.appendChild(a);
      } else {
        from.textContent = by || host || 'Unknown source';
      }
    }
    if (!quiet) cell.scrollIntoView({ block: 'nearest', inline: 'nearest' });
  }

  function move(dx, dy) {
    var rows = visibleRows(); if (!rows.length) return;
    if (!selected || !selected.isConnected || selected.parentElement.hidden) { select(dataCells(rows[0])[0]); return; }
    var tr = selected.parentElement;
    var col = dataCells(tr).indexOf(selected);
    var r = rows.indexOf(tr) + dy;
    r = Math.max(0, Math.min(rows.length - 1, r));
    var cells = dataCells(rows[r]);
    select(cells[Math.max(0, Math.min(cells.length - 1, col + dx))]);
  }

  // ---- follow / jump ----
  function unfollow() { follow = false; if (isActive() && $('wb-jump')) $('wb-jump').hidden = false; }
  function jump() {
    follow = true;
    var box = $('wb-gridbox'); if (box) box.scrollTop = box.scrollHeight;
    if ($('wb-jump')) $('wb-jump').hidden = true;
  }

  // ---- events ----
  root.addEventListener('click', function (e) {
    var t = e.target;
    if (t.closest('#wb-jump')) { jump(); return; }
    if (t.closest('[data-select-mode]')) { setSelecting(!selecting); return; }
    var noteB = t.closest('.ra [data-row-note]');
    if (noteB && noteB.closest(ROWS)) { toggleNote(noteB.closest('tr')); return; }
    var focusBtn = t.closest('[data-focus]');
    if (focusBtn) { var el = document.querySelector(focusBtn.getAttribute('data-focus')); if (el) el.focus(); return; }
    // In Select mode the whole row-number cell is the checkbox's touch target.
    var rhCell = selecting && t.closest('#wb-rows td.rh');
    if (rhCell && !t.classList.contains('pick')) {
      var pick = rhCell.querySelector('.pick');
      if (pick) { pick.checked = !pick.checked; syncPicks(); }
      return;
    }
    var cell = t.closest('#wb-rows td');
    if (cell && !t.closest('button') && !cell.classList.contains('rh') && !cell.classList.contains('act') && !cell.parentElement.classList.contains('ghost')) {
      select(cell);
    }
  });

  root.addEventListener('keydown', function (e) {
    if (!e.target.closest || !e.target.closest('#wb-gridbox')) return;
    if (e.target.matches('input:not([type="checkbox"]), textarea')) return;   // a box's field (a reason, a row's note): its own keys
    var d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
    if (!d) return;
    e.preventDefault();
    move(d[0], d[1]);
  });

  var box = $('wb-gridbox');
  if (box) {
    // Any way the user leaves the bottom (wheel, scrollbar drag, PageUp, Home, touch) stops
    // following; coming back to the bottom resumes it. Our own scrolls land at the bottom.
    box.addEventListener('scroll', function () {
      if (box.scrollHeight - box.scrollTop - box.clientHeight < 24) {
        if (!follow) { follow = true; if ($('wb-jump')) $('wb-jump').hidden = true; }
      } else if (follow) {
        unfollow();
      }
    }, { passive: true });
  }

  // ---- select mode ----
  function addPick(tr) {
    if (tr.classList.contains('ghost')) return;
    var rh = tr.querySelector('td.rh');
    if (!rh || rh.querySelector('.pick')) return;
    var num = rh.textContent;
    rh.textContent = '';
    var box = document.createElement('input');
    box.type = 'checkbox'; box.className = 'pick'; box.name = 'ids[]'; box.value = tr.getAttribute('data-row-id');
    box.setAttribute('form', 'wb-bulk');
    box.setAttribute('aria-label', 'Select row ' + num);
    var n = document.createElement('span'); n.className = 'rn'; n.textContent = num;
    rh.appendChild(box); rh.appendChild(n);
  }
  function syncPicks() {
    var body = $('wb-rows'); if (!body) return;
    if (selecting) Array.prototype.slice.call(body.querySelectorAll('tr')).forEach(addPick);
    else Array.prototype.slice.call(body.querySelectorAll('td.rh .pick')).forEach(function (b) { b.remove(); });
    var n = body.querySelectorAll('td.rh .pick:checked').length;
    if ($('wb-picked')) $('wb-picked').textContent = fmt(n) + ' selected';
    // Select all speaks for the rows the view shows: ticked when each is, part ticked when some are, off with none to show.
    var all = $('wb-pick-all');
    if (all) {
      var shown = visibleRows(), on = shown.filter(function (tr) { return tr.querySelector('td.rh .pick:checked'); }).length;
      all.checked = on > 0 && on === shown.length;
      all.indeterminate = on > 0 && on < shown.length;
      all.disabled = !shown.length;
    }
    var bulk = $('wb-bulk');
    // With no row picked the marks are off: aria-disabled, so Cut selected keeps the focus its question gives back (a click on
    // one sends nothing: the reason picker's click handler). Kept under a hold while the search plans (sj.js sjHold), put back with it.
    if (bulk) bulk.querySelectorAll('button[type="submit"]').forEach(function (b) {
      if (window.sjHold) window.sjHold.disable(b, n === 0);
      else if (n === 0) b.setAttribute('aria-disabled', 'true'); else b.removeAttribute('aria-disabled');
    });
  }
  function setSelecting(on) {
    if (!on && why && why.bulk) closeWhy(true);   // Select ends: Cut selected's question with it, what was given saved
    selecting = on;
    var wb = $('wb'); if (wb) wb.classList.toggle('selecting', on);
    syncSelect();
    if ($('wb-bulk')) $('wb-bulk').hidden = !on;
    syncPicks();
  }
  // The toggle in the sheet's corner (#wb-head, drawn again when a column changes) says whether Select is on.
  function syncSelect() { var btn = root.querySelector('[data-select-mode]'); if (btn) btn.setAttribute('aria-pressed', String(selecting)); }
  // The decision strip's New limit: its field takes the focus when it opens; Cancel or Escape closes it.
  document.addEventListener('toggle', function (e) {
    var d = e.target;
    if (d.classList && d.classList.contains('newlim') && d.open) { var n = d.querySelector('input[name="credits"]'); if (n) n.focus(); }
  }, true);
  document.addEventListener('click', function (e) {
    var c = e.target.closest && e.target.closest('[data-newlim-cancel]');
    if (c) { var d = c.closest('details.newlim'); if (d) { d.open = false; var s = d.querySelector('summary'); if (s) s.focus(); } }
  });
  document.addEventListener('keydown', function (e) {
    var d = e.key === 'Escape' && e.target.closest && e.target.closest('details.newlim[open]');
    if (d) { d.open = false; var s = d.querySelector('summary'); if (s) s.focus(); }
  });
  // The small menu beside Pause closes on an outside click or Escape.
  document.addEventListener('click', function (e) {
    root.querySelectorAll('details.ctl-more[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
  });
  root.addEventListener('keydown', function (e) {
    var d = e.key === 'Escape' && e.target.closest && e.target.closest('details.ctl-more[open]');
    if (d) { d.open = false; var s = d.querySelector('summary'); if (s) s.focus(); }
  });
  root.addEventListener('change', function (e) {
    if (e.target.id === 'wb-pick-all') {   // every row the view shows, ticked or cleared
      var to = e.target.checked;
      visibleRows().forEach(function (tr) { var p = tr.querySelector('td.rh .pick'); if (p) p.checked = to; });
      syncPicks();
      return;
    }
    if (e.target.classList && e.target.classList.contains('pick')) syncPicks();
  });
  // The rows the view shows change with the view (wb-filters.js: sj:view) and as rows come (sj:rows, hidden or shown there
  // after this): Select all follows.
  root.addEventListener('sj:view', function () { if (selecting) syncPicks(); });
  root.addEventListener('sj:rows', function () { if (selecting) setTimeout(syncPicks, 0); });

  // ---- the reason picker after a cut ----
  // Clicking ✕ saves the cut right away, then a small picker asks why: the five reasons as chips
  // and an optional note (Restore asks nothing: the row is back, locked). A chip saves its reason with the note at
  // once (the same mark again, with codes[id] and reasons[id]); Other waits for the note. Enter or
  // leaving the picker saves what was given; Esc skips. A row the view would hide now (a cut on
  // Found) stays in view (struck through) until the question is answered.
  // Cut selected (the bulk bar) asks the same, under the bar, once its cut is saved: the answer is one reason and code for
  // every row it cut (the shared reason and code), and those rows stay in view alike. Restore selected asks nothing.
  // A row of the plan card's first look (_look_row) has the same Cut and the same picker, under its own row there.
  var REASONS = {
    cut: [['wrong_entity', 'Not what I asked for'], ['not_entity', 'Not an entry', 'A category, a directory or a list page, not an entry'],
      ['outside_area', 'Outside the area'], ['duplicate', 'Duplicate'], ['other', 'Other']]
  };
  // The question: { ids, mark, shown, code, label (a row's: its mark button), bulk (Cut selected's), ready (bulk: its cut saved), box }
  var why = null;
  var whyPost = null;   // the reason POST in flight (a later mark waits for it, so the two never race)
  function postWhy(w, text, code) {
    var vals = { 'ids[]': w.bulk ? w.ids : w.ids[0], mark: w.mark };
    if (w.bulk) { vals.reason = text; if (code) vals.code = code; }
    else { vals['reasons[' + w.ids[0] + ']'] = text; if (code) vals['codes[' + w.ids[0] + ']'] = code; }
    var done = function () { if (whyPost === p) whyPost = null; };
    var p = whyPost = Promise.resolve(htmx.ajax('POST', '/datasets/' + encodeURIComponent(root.getAttribute('data-dataset')) + '/rows/mark',
      { values: vals, target: '#wb-state', swap: 'outerHTML' })).then(done, done);
  }
  function bulkCut() { var f = $('wb-bulk'); return f && f.querySelector('button[name="mark"][value="cut"]'); }
  function askedRows(w) { return (w.bulk ? w.ids.map(function (id) { return $('r-' + id); }) : [rowById(w.tr, w.ids[0])]).filter(Boolean); }
  // Focus goes back to the button that opened the picker (or what took its place once the row came back).
  var refocus = null;   // { id, label } a row's mark, or { bulk: true } Cut selected
  function focusBack() {
    if (!refocus) return;
    var b = null;
    if (refocus.bulk) { b = bulkCut(); if (b && (b.disabled || b.closest('[hidden]'))) b = null; }
    else {
      var row = rowById(refocus.tr, refocus.id);
      b = row && !row.hidden && (row.querySelector('.ra button[aria-label="' + refocus.label + '"]') || row.querySelector('.ra button[hx-vals]'));
    }
    (b || $('wb-gridbox') || root).focus();
  }
  function closeWhy(commit, code) {
    var w = why; why = null;
    if (!w || !w.shown) return;   // never asked: nothing to save, the focus stays where it is
    refocus = w.bulk ? { bulk: true } : { id: w.ids[0], label: w.label || '', tr: w.tr || '' };
    var input = w.box && w.box.querySelector('.why-in');
    var text = input ? input.value.trim() : '';
    if (w.box && w.box.parentNode) w.box.parentNode.removeChild(w.box);
    var trs = askedRows(w);
    trs.forEach(function (tr) { tr.classList.remove('why-open'); });
    if (trs.length) rowsChanged(trs);   // answered: the view may hide them now
    code = code || w.code || '';
    if (commit && (text || code)) { postWhy(w, text, code); focusBack(); return; }
    focusBack();
    refocus = null;
  }
  function openWhy() {
    var w = why;
    if (!w || w.shown || (w.bulk && !w.ready)) return;
    var form = $('wb-bulk'), tr = w.bulk ? null : rowById(w.tr, w.ids[0]);
    var at = w.bulk ? (form && !form.hidden ? form : null) : (tr && tr.querySelector('td.act'));
    if (!at) return;
    w.shown = true;
    var ask = w.bulk && w.ids.length > 1 ? 'Why cut these ' + fmt(w.ids.length) + ' rows?' : 'Why cut it?';
    var box = w.box = document.createElement('div'); box.className = 'why-box';
    box.setAttribute('role', 'group'); box.setAttribute('aria-label', ask);
    var head = document.createElement('p'); head.className = 'why-h';
    head.textContent = ask + ' (optional)';
    box.appendChild(head);
    var chips = document.createElement('div'); chips.className = 'why-chips';
    var input = document.createElement('input');
    (REASONS[w.mark] || []).forEach(function (r) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'why-c'; b.textContent = r[1];
      b.setAttribute('data-code', r[0]); b.setAttribute('aria-pressed', 'false');
      if (r[2]) b.title = r[2];
      b.addEventListener('click', function (e) {
        e.preventDefault(); e.stopPropagation();
        if (why !== w) return;
        if (r[0] === 'other') {   // Other: the note says why
          w.code = 'other';
          b.setAttribute('aria-pressed', 'true');
          input.placeholder = 'Say why, then press Enter';
          input.focus();
          return;
        }
        closeWhy(true, r[0]);
      });
      chips.appendChild(b);
    });
    box.appendChild(chips);
    input.type = 'text'; input.className = 'why-in'; input.maxLength = 300;
    input.placeholder = 'Add a note (optional)'; input.setAttribute('aria-label', 'Note (optional)');
    input.autocomplete = 'off';
    box.addEventListener('keydown', function (e) {
      if (why !== w) return;
      if (e.key === 'Enter' && e.target === input) { e.preventDefault(); e.stopPropagation(); closeWhy(true); }
      else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); input.value = ''; w.code = ''; closeWhy(false); }
    });
    // Leaving the picker (not moving within it) saves what was given.
    box.addEventListener('focusout', function (e) {
      if (e.relatedTarget && box.contains(e.relatedTarget)) return;
      setTimeout(function () { if (why === w && box.isConnected && !box.contains(document.activeElement)) closeWhy(true); }, 0);
    });
    box.appendChild(input);
    at.appendChild(box);
    askedRows(w).forEach(function (row) { row.classList.add('why-open'); });
    // Never cut off: a row's opens upward near the bottom of the grid, the bar's upward when the table (in the window) has
    // no room below it.
    var g = w.bulk ? $('wb') : null;
    g = g ? g.getBoundingClientRect() : (w.bulk ? null : boundsOf(tr));
    if (g && w.bulk) g = { top: Math.max(0, g.top), bottom: Math.min(window.innerHeight, g.bottom) };
    upward(box, (w.bulk ? form : tr).getBoundingClientRect(), g, w.bulk ? 6 : 0);
    var first = chips.querySelector('button'); (first || input).focus();
  }
  // A box under its anchor (r) opens upward when it has no room below inside g and has room above.
  function upward(box, r, g, gap) {
    if (g && r.bottom + gap + box.offsetHeight > g.bottom && r.top - gap - box.offsetHeight > g.top) box.classList.add('up');
  }
  var replaying = null;   // a mark click held back until the pending reason has been saved
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.ra button[hx-vals], #wb-bulk button[name="mark"]');
    if (!b) return;
    var bulk = !!b.closest('#wb-bulk'), v = null;
    // A bulk mark with no row picked is off (aria-disabled, syncPicks): it sends nothing.
    if (bulk && !document.querySelector('#wb-rows td.rh .pick:checked')) { e.preventDefault(); e.stopPropagation(); return; }
    if (!bulk) { try { v = JSON.parse(b.getAttribute('hx-vals')); } catch (err) { return; } }
    if (replaying === b) replaying = null;
    else {
      // Marking while a reason is open: save the reason once, then send the new mark.
      if (why) closeWhy(true);
      if (whyPost) {
        e.stopPropagation(); e.preventDefault();
        replaying = b;
        whyPost.then(function () { if (replaying === b) b.click(); });
        return;
      }
    }
    // Cut selected's question is set as its cut leaves (htmx:beforeSend, below), with the rows it sends.
    if (v && v['ids[]'] && v.mark === 'cut') why = { ids: [v['ids[]']], mark: v.mark, shown: false, code: '', label: b.getAttribute('aria-label') || '', tr: (b.closest('tr') || {}).id || '' };
  }, true);
  document.body.addEventListener('htmx:beforeSend', function (e) {
    var d = e.detail || {}, f = d.requestConfig && d.requestConfig.formData;
    if (!d.elt || d.elt.id !== 'wb-bulk' || !f || f.get('mark') !== 'cut') return;
    if (why) closeWhy(true);
    var ids = f.getAll('ids[]').map(String);
    if (ids.length) why = { ids: ids, mark: 'cut', shown: false, code: '', bulk: true, ready: false };
  });
  // Its cut saved: the question opens once the rows are back (htmx:afterSettle). Refused or lost: nothing was cut, nothing to ask.
  document.body.addEventListener('htmx:afterRequest', function (e) {
    var d = e.detail || {};
    if (!why || !why.bulk || why.shown || !d.elt || d.elt.id !== 'wb-bulk') return;
    if (d.successful) why.ready = true; else why = null;
  });

  // ---- a note about one row (its ✎) ----
  // ✎ on every row opens a small box in the reason picker's style: "Note about this row" and one field, its words if the row has
  // a note. Enter saves, Esc cancels, and leaving the box with its words changed saves them; the focus goes back to ✎ (unless
  // the person took it somewhere else). Saving posts the words with the row to the steering path (/steer with row=,
  // DatasetController::rowNote), which names the row in the note and keeps the note on the row: the answer puts the row's ✎
  // back out of band (filled, or not), the row and the box left alone. Changed words replace the note, none delete it, the
  // same words send nothing. While the answer is on its way the box is busy (a spinner, its field read-only) and saves nothing
  // more; a refusal is said in the box, the words kept. "Apply this change" (sj.js, while a run goes on) sends its form again.
  var NOTE_HINT = 'What should the search learn from this row?';
  var noteOpen = null;    // the box open on a row: { id, box, head, input, msg, was, busy, asking }
  var noteAsked = null;   // the box whose save "Apply this change" asks about
  function focusLost() { var a = document.activeElement; return !a || a === document.body || !a.isConnected; }
  function toggleNote(tr) {
    if (!tr) return;
    if (noteOpen && noteOpen.tr === tr.id && noteOpen.box.isConnected) { leaveNote(noteOpen, true); return; }   // ✎ again: done with it
    openNote(tr);
  }
  function openNote(tr) {
    var id = tr.getAttribute('data-row-id'), at = tr.querySelector('td.act'), btn = tr.querySelector('.ra [data-row-note]');
    if (!at || !btn) return;
    if (noteOpen) leaveNote(noteOpen, false);   // another row's box: its words saved as leaving it saves them
    if (why) closeWhy(true);
    // The row and its ✎ by their own ids (the table's, or the first look's on the plan card), and the box's ids from them.
    var key = tr.id === 'r-' + id ? id : tr.id;
    var n = { id: id, tr: tr.id, btn: btn.id, was: btn.getAttribute('data-note') || '', busy: false, asking: false };
    var box = n.box = document.createElement('form');
    box.className = 'why-box note-box';
    box.setAttribute('role', 'group'); box.setAttribute('aria-labelledby', 'rn-h-' + key);
    box.setAttribute('hx-post', '/datasets/' + encodeURIComponent(root.getAttribute('data-dataset')) + '/steer');
    box.setAttribute('hx-target', 'find .note-msg'); box.setAttribute('hx-swap', 'innerHTML');
    var row = document.createElement('input'); row.type = 'hidden'; row.name = 'row'; row.value = id;
    var head = n.head = document.createElement('label');
    head.className = 'why-h'; head.id = 'rn-h-' + key; head.htmlFor = 'rn-in-' + key; head.textContent = NOTE_LABEL;
    var input = n.input = document.createElement('input');
    input.type = 'text'; input.className = 'why-in'; input.id = 'rn-in-' + key; input.name = 'guidance'; input.maxLength = 300;
    input.placeholder = NOTE_HINT; input.autocomplete = 'off'; input.value = n.was;
    var msg = n.msg = document.createElement('span'); msg.className = 'note-msg';
    box.appendChild(row); box.appendChild(head); box.appendChild(input); box.appendChild(msg);
    box.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && e.target === input) { e.preventDefault(); e.stopPropagation(); saveNote(n); }
      else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); if (!n.busy) closeNote(n, true); }
    });
    // Leaving the box (not moving within it) saves changed words; not while its answer, or its "Apply this change", is awaited.
    box.addEventListener('focusout', function (e) {
      if (e.relatedTarget && box.contains(e.relatedTarget)) return;
      setTimeout(function () { if (box.isConnected && !box.contains(document.activeElement)) leaveNote(n, false); }, 0);
    });
    // The box's own request (its answer may take the form out of the page: these hear it all the same).
    box.addEventListener('htmx:beforeRequest', function (e) { if (e.detail.elt === box) noteBusy(n, true); });
    box.addEventListener('htmx:responseError', function (e) {
      if (e.detail.elt !== box) return;
      e.detail.sjHandled = true;   // said here, in the box: no second toast
      var x = e.detail.xhr, t = x && x.status === 409 ? String(x.responseText || '').trim().slice(0, 300) : '';
      noteSays(n, t || "Couldn't save that. Try again.");
    });
    box.addEventListener('htmx:afterRequest', function (e) { if (e.detail.elt === box) noteAnswered(n, e.detail); });
    at.appendChild(box);
    tr.classList.add('why-open');
    if (window.htmx) window.htmx.process(box);
    upward(box, tr.getBoundingClientRect(), boundsOf(tr), 0);
    noteOpen = n;
    input.focus();
    input.setSelectionRange(input.value.length, input.value.length);
  }
  function saveNote(n) {
    if (n.busy || n.asking || !n.box.isConnected) return;
    if (n.input.value.trim() === n.was.trim()) { closeNote(n, true); return; }   // nothing changed: nothing to send
    n.msg.textContent = '';
    if (n.box.requestSubmit) n.box.requestSubmit(); else window.htmx.trigger(n.box, 'submit');
  }
  // The person left the box: changed words saved (the box stays until its answer), else it closes. $back: the focus goes to ✎.
  function leaveNote(n, back) {
    if (n.busy || n.asking || !n.box.isConnected) return;
    if (n.input.value.trim() !== n.was.trim()) { saveNote(n); return; }
    closeNote(n, back || focusLost());
  }
  function closeNote(n, focus) {
    if (noteOpen === n) noteOpen = null;
    if (n.box.parentNode) n.box.parentNode.removeChild(n.box);
    var tr = rowById(n.tr, n.id), b = $(n.btn) || $('rn-' + n.id);
    if (tr) { tr.classList.remove('why-open'); rowsChanged([tr]); }   // answered: the view may hide it now
    if (focus) (b && !b.closest('[hidden]') ? b : ($('wb-gridbox') || root)).focus();
  }
  function noteBusy(n, on) {
    n.busy = on;
    n.input.readOnly = on;
    n.box.classList.toggle('is-busy', on);
    var sp = n.head.querySelector('.spin');
    if (on && !sp) { sp = document.createElement('span'); sp.className = 'spin'; sp.setAttribute('aria-hidden', 'true'); n.head.appendChild(sp); }
    if (!on && sp) sp.remove();
  }
  function noteSays(n, text) {
    var s = document.createElement('span');
    s.className = 'msg err bare'; s.setAttribute('role', 'alert'); s.textContent = text;
    n.msg.textContent = ''; n.msg.appendChild(s);
  }
  function noteAnswered(n, d) {
    noteBusy(n, false);
    if (d.xhr && d.xhr.getResponseHeader('HX-Retarget') === '#sj-apply') { n.asking = true; noteAsked = n; return; }   // asked first
    n.asking = false;
    var ok = d.successful && n.msg.querySelector('[data-cmp-ok]');
    if (ok) {
      // Saved or deleted: its ✎ came back with the answer. The feed and "Your notes" show the note (drawn again).
      var said = ok.textContent;
      closeNote(n, focusLost() || n.box.contains(document.activeElement));
      if (window.sjAnnounce && said) window.sjAnnounce(said);
      document.dispatchEvent(new CustomEvent('sj:feed-stale'));
      return;
    }
    // Refused or failed: said in the box, the words kept to try again.
    if (n.box.isConnected && (focusLost() || n.box.contains(document.activeElement))) n.input.focus();
  }
  // "Apply this change" closed: Apply sent the box's form again (it is busy now); Cancel saved nothing, the box is as it was.
  var applyHost = $('sj-apply');
  if (applyHost && window.MutationObserver) new MutationObserver(function () {
    var n = noteAsked;
    if (!n || applyHost.querySelector('[data-apply-form]')) return;
    noteAsked = null;
    n.asking = false;
    if (!n.busy && n.box.isConnected) n.input.focus();
  }).observe(applyHost, { childList: true });
  // ✎ of the open box closes it: pressed, it keeps the focus in the box, so leaving it does not save first.
  root.addEventListener('mousedown', function (e) {
    var b = e.target.closest && e.target.closest('.ra [data-row-note]');
    if (b && b.closest(ROWS) && noteOpen && noteOpen.box.isConnected && b.id === noteOpen.btn) e.preventDefault();
  });

  // ---- marking one cell wrong, from the cell bar ----
  // The cell bar's "Mark wrong" menu posts the selected cell's row, column and reason to
  // /cells/mark; the row comes back out of band (a wrong value leaves the cell) and the cell is
  // selected again. A marked cell's bar says how it was marked, with Clear mark in the menu.
  var CELL_REASONS = { wrong_value: 'Wrong value', wrong_column: 'Wrong column', other_entity: 'Belongs to another entry' };
  var cellPending = null;   // { id, col } the cell to select again once its row is back
  function heads() { return Array.prototype.slice.call(root.querySelectorAll('thead tr.names th[data-col]')); }
  function columnOf(col) {
    var th = heads()[col];
    return th ? th.getAttribute('data-col') : '';
  }
  function labelOf(name) {
    var th = heads().filter(function (h) { return h.getAttribute('data-col') === name; })[0];
    var t = th && th.querySelector('.hdn');
    return t ? t.textContent : name;
  }
  // "Move to <column>": the row's empty columns of the same type, or of plain text.
  function moveTargets(tr, col) {
    var hs = heads(), from = hs[col], cells = dataCells(tr), out = [];
    if (!from) return out;
    var type = from.getAttribute('data-type') || 'string';
    hs.forEach(function (h, i) {
      var t = h.getAttribute('data-type') || 'string';
      if (i === col || !(t === type || t === 'string' || t === 'text')) return;
      if (cells[i] && cells[i].classList.contains('miss') && !cells[i].classList.contains('mk')) out.push(h.getAttribute('data-col'));
    });
    return out;
  }
  function cellMarkOf(tr, col) {
    try { return (JSON.parse(tr.getAttribute('data-cell-marks') || '[]')[col]) || null; } catch (err) { return null; }
  }
  function syncCellMark(tr, col) {
    var btn = $('wb-mark'), note = $('wb-mk');
    var name = columnOf(col);
    var m = name ? cellMarkOf(tr, col) : null;
    if (btn) {
      btn.hidden = !name;
      var menu = $('wb-mark-menu');
      if (menu) {
        menu.querySelectorAll('[data-cell-code]').forEach(function (b) {
          var c = b.getAttribute('data-cell-code');
          if (c === 'clear') b.hidden = !m;
          else b.setAttribute('aria-pressed', String(!!m && m.c === c));
        });
        var hr = menu.querySelector('[data-cell-clear]'); if (hr) hr.hidden = !m;
        var list = menu.querySelector('[data-move-list]');
        if (list) {
          while (list.firstChild) list.removeChild(list.firstChild);
          if (!m && name) moveTargets(tr, col).forEach(function (to) {
            var b = document.createElement('button');
            b.type = 'button'; b.setAttribute('data-cell-code', 'wrong_column'); b.setAttribute('data-move-to', to);
            b.textContent = 'Move to ' + labelOf(to);
            list.appendChild(b);
          });
        }
      }
    }
    if (note) {
      note.classList.remove('msg', 'err', 'bare'); note.classList.add('why'); note.removeAttribute('role');
      note.textContent = m ? 'Marked: ' + (CELL_REASONS[m.c] || m.c) + (m.to ? ', moved to ' + labelOf(m.to) : '') + '. Left out of the export.' : '';
      note.title = note.textContent;
      note.hidden = !m;
    }
  }
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#wb-mark-menu [data-cell-code]');
    if (!b || !selected || !selected.isConnected) return;
    var tr = selected.parentElement, col = dataCells(tr).indexOf(selected), name = columnOf(col);
    var menu = $('wb-mark-menu'), trigger = $('wb-mark');
    if (menu) menu.hidden = true;
    if (trigger) { trigger.setAttribute('aria-expanded', 'false'); trigger.focus(); }
    if (!name) return;
    cellPending = { id: tr.getAttribute('data-row-id'), col: col };
    htmx.ajax('POST', '/datasets/' + encodeURIComponent(root.getAttribute('data-dataset')) + '/cells/mark', {
      values: { row: cellPending.id, column: name, code: b.getAttribute('data-cell-code'), move_to: b.getAttribute('data-move-to') || '' },
      target: '#wb-state', swap: 'outerHTML', source: trigger || undefined   // the Mark wrong button shows it is working
    });
  });
  // ---- a value's versions (refresh_core): History in the cell bar when a refresh changed the value ----
  function cellHistOf(tr, col) {
    try { return Number((JSON.parse(tr.getAttribute('data-cell-hist') || '[]')[col]) || 0); } catch (err) { return 0; }
  }
  function syncCellHist(tr, col) {
    var btn = $('wb-hist'), menu = $('wb-hist-menu');
    if (!btn) return;
    btn.hidden = !columnOf(col) || cellHistOf(tr, col) < 1;
    if (menu && !menu.hidden) { menu.hidden = true; btn.setAttribute('aria-expanded', 'false'); }
  }
  // Opened: its versions loaded for the selected cell (the menu says it is loading meanwhile).
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#wb-hist');
    if (!b || !selected || !selected.isConnected) return;
    var tr = selected.parentElement, col = dataCells(tr).indexOf(selected), name = columnOf(col), menu = $('wb-hist-menu');
    if (!name || !menu) return;
    menu.innerHTML = '<p class="head"><span class="spin" aria-hidden="true"></span> Loading the versions…</p>';
    htmx.ajax('GET', '/datasets/' + encodeURIComponent(root.getAttribute('data-dataset')) + '/cells/history?row=' + encodeURIComponent(tr.getAttribute('data-row-id'))
      + '&column=' + encodeURIComponent(name), { target: '#wb-hist-menu', swap: 'innerHTML' });
  });
  // Restore: that version becomes the value again (kept as a version too); the row comes back in place and the cell is selected again.
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#wb-hist-menu [data-restore]');
    if (!b || !selected || !selected.isConnected) return;
    var tr = selected.parentElement, col = dataCells(tr).indexOf(selected), name = columnOf(col);
    var menu = $('wb-hist-menu'), trigger = $('wb-hist');
    if (menu) menu.hidden = true;
    if (trigger) { trigger.setAttribute('aria-expanded', 'false'); trigger.focus(); }
    if (!name) return;
    cellPending = { id: tr.getAttribute('data-row-id'), col: col };
    htmx.ajax('POST', '/datasets/' + encodeURIComponent(root.getAttribute('data-dataset')) + '/cells/restore', {
      values: { row: cellPending.id, column: name, version: b.getAttribute('data-restore') },
      target: '#wb-state', swap: 'outerHTML', source: trigger || undefined   // History shows it is working
    });
  });

  // A refused cell mark: its error line, in the cell bar.
  document.body.addEventListener('htmx:responseError', function (e) {
    var path = (e.detail && e.detail.pathInfo && e.detail.pathInfo.requestPath) || '';
    if (!/\/cells\/(mark|restore)$/.test(path)) return;
    cellPending = null;
    e.detail.sjHandled = true;   // said here, in the cell bar: no second toast
    var note = $('wb-mk');
    if (note && window.sjMsg) window.sjMsg(note, 'error', /restore$/.test(path) ? "Couldn't restore that value. Reload and try again." : "Couldn't mark that cell. Reload and try again.");
  });

  // An out-of-band row swap (a cut or a restore) replaces the <tr>: keep its row number, keep it out of view if it was, tell the views.
  var oobRows = [];
  document.body.addEventListener('htmx:oobBeforeSwap', function (e) {
    var old = e.detail && e.detail.target;
    if (!old || old.tagName !== 'TR' || !old.closest('#wb-rows')) return;
    var frag = e.detail.fragment, fresh = frag && (frag.tagName === 'TR' ? frag : frag.querySelector && frag.querySelector('tr'));
    oobRows.push(old.id);
    if (old.hidden && fresh) fresh.hidden = true;
    var rh = fresh && fresh.querySelector('td.rh'), was = old.querySelector('td.rh');
    if (rh && was) rh.textContent = was.textContent;
  });

  // The search and row actions swap #wb-state (plus out-of-band regions): resync and go live again.
  document.body.addEventListener('htmx:afterSettle', function () {
    if (why && !why.shown) openWhy();
    if (refocus && !why) { focusBack(); refocus = null; }   // the row came back after the reason was saved
    if (cellPending) {   // the marked cell's row was replaced: select the cell again
      var ptr = $('r-' + cellPending.id), pc = ptr ? dataCells(ptr)[cellPending.col] : null;
      cellPending = null;
      if (pc) select(pc, true);
    }
    syncState(known);
    if (oobRows.length) { rowsChanged(oobRows.map($).filter(Boolean)); oobRows = []; }
    syncPicks();
    if (isActive()) connect();
  });

  // Rows changed from a view over the table (Review's merge of duplicates, sj:rows-changed): on a search that is not live, one
  // pass of the stream brings them, its row updates and removals, then its state, as while it runs.
  document.body.addEventListener('sj:rows-changed', function () { connect(); });

  // (The Steer box is retired: the command center's prompt takes its notes, cc.js.)

  // The elapsed time beside Pause ticks here each second, from the server's figure as it was
  // rendered (data-elapsed) plus the time since this page got it: no clock skew, no server traffic.
  // A new state frame brings a fresh figure and the count restarts from it.
  function clockOf(s) {
    s = Math.max(0, Math.floor(s));
    var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), r = s % 60;
    return h > 0 ? h + ':' + String(m).padStart(2, '0') + ':' + String(r).padStart(2, '0') : m + ':' + String(r).padStart(2, '0');
  }
  setInterval(function () {
    var el = $('wb-elapsed');
    if (!el || el.getAttribute('data-live') !== '1') return;
    if (!el.__t0) { el.__t0 = Date.now(); }
    var s = (parseInt(el.getAttribute('data-elapsed'), 10) || 0) + (Date.now() - el.__t0) / 1000;
    el.textContent = clockOf(s);
    el.setAttribute('aria-label', 'Running for ' + (s < 60 ? 'under a minute' : Math.ceil(s / 60) + ' min'));
  }, 1000);
  // The time limit's gauges (the command center's top line, its spend popover: _state/spend.tpl.php) tick the same way while
  // a run goes: the share of the limit used and its figures, from the rendered seconds plus the time since.
  setInterval(function () {
    Array.prototype.forEach.call(document.querySelectorAll('[data-gauge-time][data-live="1"]'), function (g) {
      if (!g.__t0) { g.__t0 = Date.now(); }
      var limit = parseInt(g.getAttribute('data-limit'), 10) || 0;
      if (limit <= 0) return;
      var s = Math.min(limit, (parseInt(g.getAttribute('data-elapsed'), 10) || 0) + (Date.now() - g.__t0) / 1000);
      var pct = Math.min(100, s / limit * 100), said = clockOf(s) + ' of ' + clockOf(limit);
      var fill = g.querySelector('.cc-time__fill, .cc-lim__fill'), bar = g.matches('[role="meter"]') ? g : g.querySelector('[role="meter"]');
      var n = g.querySelector('.cc-lim__n');
      if (fill) fill.style.inlineSize = pct.toFixed(1) + '%';
      if (bar) { bar.setAttribute('aria-valuenow', String(Math.round(pct))); bar.setAttribute('aria-valuetext', said); }
      if (n) n.textContent = clockOf(s) + ' / ' + clockOf(limit);
      if (g.hasAttribute('title')) g.setAttribute('title', 'Time: ' + said);
      g.classList.toggle(g.classList.contains('cc-time') ? 'cc-time--near' : 'cc-lim__m--near', pct >= 90);
    });
  }, 1000);

  // ---- column menus ----
  // A header menu is fixed-positioned under its name so the scrolling grid can't clip it.
  var headSig = (function () { var r = document.querySelector('#wb-head tr.letters'); return r ? r.getAttribute('data-sig') : ''; })();
  function placeMenu(trigger) {
    var menu = document.querySelector(trigger.getAttribute('data-menu-target'));
    if (!menu || menu.hidden || !trigger.closest('#wb-head')) return;
    var r = trigger.getBoundingClientRect();
    var left = Math.max(8, Math.min(r.left, window.innerWidth - menu.offsetWidth - 8));
    menu.style.left = left + 'px';
    menu.style.top = (r.bottom + 6) + 'px';
    var th = trigger.closest('th'); if (th) th.classList.add('menu-open');
    var first = menu.querySelector('input:not([type="hidden"]):not([disabled]), select:not([disabled])'); if (first) first.focus();
  }
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('#wb-head [data-menu]');
    if (t) { setTimeout(function () { placeMenu(t); }, 0); }
    Array.prototype.slice.call(document.querySelectorAll('#wb-head th.menu-open')).forEach(function (th) {
      var b = th.querySelector('[data-menu]');
      if (!b || b.getAttribute('aria-expanded') !== 'true') th.classList.remove('menu-open');
    });
  });
  // The country/city box only shows for checks that take an argument.
  root.addEventListener('change', function (e) {
    var sel = e.target.closest && e.target.closest('[data-val-kind]');
    if (!sel) return;
    var wrap = sel.closest('form').querySelector('[data-val-arg]');
    if (!wrap) return;
    var hints = { phone: 'Country code, e.g. DE', geo: 'City, e.g. Berlin' };
    wrap.hidden = !hints[sel.value];
    var inp = wrap.querySelector('input'); if (inp) inp.placeholder = hints[sel.value] || '';
  });
  // Scrolling the grid would leave a fixed menu behind: close it.
  if (box) box.addEventListener('scroll', function () {
    if (document.querySelector('#wb-head [data-menu][aria-expanded="true"]')) document.dispatchEvent(new MouseEvent('click', { bubbles: true }));
  }, { passive: true });
  // A column change swaps the header rows only; the rows under it need the page again.
  // Otherwise focus goes back to the header button of the column that was edited.
  var lastHead = null;
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('#wb-head [data-menu]');
    if (t) lastHead = t.getAttribute('data-menu-target');
  });
  document.body.addEventListener('htmx:afterSettle', function (e) {
    var r = document.querySelector('#wb-head tr.letters');
    if (!r || !e.target || e.target.id !== 'wb-head') return;
    var sig = r.getAttribute('data-sig');
    if (sig !== headSig) { location.reload(); return; }
    headSig = sig;
    syncSelect();   // the corner's toggle came again with the header
    var back = lastHead && document.querySelector('#wb-head [data-menu-target="' + lastHead + '"]');
    if (back) back.focus();
  });

  // ---- export menu ----
  var exportMenu = $('export-menu');
  // Which rows (RowConfirmation): the confirmed ones by default, all of them (rows=all, with their level in a Confirmed column).
  function exportAll() {
    var which = exportMenu.querySelector('[data-export-which]');
    var all = exportMenu.querySelector('[data-export-rows][value="all"]');
    return !!(which && !which.hidden && all && all.checked);
  }
  function exportQuery(fmt) {
    var c = exportMenu.querySelector('[data-export-complete]');
    return '?format=' + fmt + (c && c.checked ? '&complete=1' : '') + (exportAll() ? '&rows=all' : '');
  }
  function syncExport() {
    if (!exportMenu) return;
    var s = stateEl() || exportMenu, num = function (a) { return parseInt(s.getAttribute(a), 10) || 0; };
    var n = num('data-count'), conf = s.hasAttribute('data-confirmed') ? num('data-confirmed') : n;
    var done = num('data-complete'), doneConf = s.hasAttribute('data-complete-confirmed') ? num('data-complete-confirmed') : done;
    // The choice shows while a row is partly confirmed: otherwise every row is a confirmed one.
    var which = exportMenu.querySelector('[data-export-which]');
    if (which) which.hidden = conf >= n;
    if (exportMenu.querySelector('[data-export-confn]')) exportMenu.querySelector('[data-export-confn]').textContent = fmt(conf);
    if (exportMenu.querySelector('[data-export-alln]')) exportMenu.querySelector('[data-export-alln]').textContent = fmt(n);
    var all = conf >= n || exportAll();
    var only = exportMenu.querySelector('[data-export-complete]').checked;
    var base = all ? n : conf, baseDone = all ? done : doneConf;
    var shown = only ? baseDone : base;
    var noun = shown === 1 ? ' row' : ' rows';
    $('export-note').textContent = !all ? 'Exports the ' + fmt(shown) + ' confirmed' + noun + (isActive() ? ' so far' : '')
      : isActive() ? 'Exports the ' + fmt(shown) + noun + ' so far' : 'Exports all ' + fmt(shown) + noun;
    exportMenu.querySelector('[data-export-n]').textContent = fmt(shown) + noun;
    exportMenu.querySelector('[data-export-cn]').textContent = fmt(baseDone);
    Array.prototype.slice.call(exportMenu.querySelectorAll('a[data-export-fmt]')).forEach(function (a) {
      a.setAttribute('href', exportMenu.getAttribute('data-export') + exportQuery(a.getAttribute('data-export-fmt')));
    });
  }
  function exportStatus(text, level) { if (window.sjMsg) window.sjMsg('export-status', level || 'info', text); }

  // Copy all: the clipboard write happens inside the click handler (browsers only allow it
  // while the click is fresh). Where the browser can't, show the text selected for Ctrl+C.
  function copyAll(btn) {
    if (window.sjBusy && window.sjBusy.isBusy(btn)) return;
    var url = exportMenu.getAttribute('data-export') + exportQuery('tsv');
    var box = $('export-copy');
    box.hidden = true;
    exportStatus('Copying…');
    if (window.sjBusy) window.sjBusy.start(btn, 'Copying…');
    // Every way this ends says so and gives the button back.
    function said(text, level) { if (window.sjBusy) window.sjBusy.stop(btn); exportStatus(text, level); }
    function fallback(text) {
      box.value = text; box.hidden = false; box.focus(); box.select();
      var ok = false;
      try { ok = document.execCommand && document.execCommand('copy'); } catch (err) { ok = false; }
      said(ok ? 'Copied. Paste it into Sheets.' : 'Press Ctrl+C to copy.', ok ? 'success' : 'info');
    }
    // Nothing to copy while the search plans or has no row: the server's own words (409, RowsOut).
    var fetched = fetch(url, { credentials: 'same-origin' }).then(function (r) {
      if (r.status === 409) return r.text().then(function (t) { var e = new Error('held'); e.said = String(t || '').trim().slice(0, 300); throw e; });
      if (!r.ok) throw new Error('export failed');
      return r.text();
    });
    function failed(err) { if (err && err.said) said(err.said, 'info'); else said("Couldn't copy the rows. Try again.", 'error'); }
    var cb = navigator.clipboard;
    if (cb && window.ClipboardItem && cb.write) {
      // Safari only keeps the click's permission across a fetch if the write starts now.
      var blob = fetched.then(function (t) { return new Blob([t], { type: 'text/plain' }); });
      cb.write([new ClipboardItem({ 'text/plain': blob })]).then(function () {
        said('Copied. Paste it into Sheets.', 'success');
      }, function () { fetched.then(fallback, failed); });
      return;
    }
    fetched.then(function (text) {
      if (cb && cb.writeText) {
        return cb.writeText(text).then(function () { said('Copied. Paste it into Sheets.', 'success'); }, function () { fallback(text); });
      }
      fallback(text);
    }, failed);
  }
  if (exportMenu) {
    root.addEventListener('click', function (e) { var b = e.target.closest && e.target.closest('[data-copy-all]'); if (b) copyAll(b); });
    exportMenu.addEventListener('change', function (e) { if (e.target.matches('[data-export-complete], [data-export-rows]')) syncExport(); });
    document.body.addEventListener('htmx:afterSettle', syncExport);
    root.addEventListener('sj:view', syncExport);
    exportMenu.parentElement.querySelector('[data-menu]').addEventListener('click', function () { exportStatus(''); $('export-copy').hidden = true; syncExport(); });
  }

  // ---- small screens: the bottom dock ----
  // Below 820px Export sits in the fixed bottom bar with the decision strip; the page gets
  // bottom padding the height of that bar so it never covers the last rows.
  var dock = $('wb-dock'), exportWrap = $('wb-export');
  var exportHome = exportWrap ? exportWrap.parentElement : null, exportNext = exportWrap ? exportWrap.nextSibling : null;
  var small = window.matchMedia ? window.matchMedia('(max-width: 820px)') : null;
  function padForDock() {
    var h = (small && small.matches && dock) ? dock.offsetHeight : 0;
    root.style.paddingBottom = h ? (h + 16) + 'px' : '';
    document.documentElement.style.setProperty('--dock-h', h + 'px');
  }
  function placeExport() {
    if (!dock || !exportWrap) return;
    if (small && small.matches) { if (exportWrap.parentElement !== dock) dock.appendChild(exportWrap); }
    else if (exportWrap.parentElement !== exportHome) exportHome.insertBefore(exportWrap, exportNext);
    padForDock();
  }
  if (small) {
    if (small.addEventListener) small.addEventListener('change', placeExport); else if (small.addListener) small.addListener(placeExport);
    placeExport();
    if (window.ResizeObserver && dock) new ResizeObserver(padForDock).observe(dock);
  }

  window.sjWorkbook = { connect: connect, applyState: applyState };
  known = status();

  if (isActive()) {
    if (box) box.scrollTop = box.scrollHeight;
    connect();
  }
})();
