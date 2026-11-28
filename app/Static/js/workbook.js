/* Workbook: the live search screen.
 *
 * Follows GET /datasets/{id}/stream (see SearchStream) while the search is planning or
 * running: appends rows (textContent only, never HTML from cell values), replaces rows that
 * changed in place (row_updates: a merge filled or confirmed fields), drops rows a merge
 * folded into another (rows_removed), swaps the state
 * regions, updates the activity line, and reconnects with its cursors when the server ends
 * a stream that is still live. Also: auto-scroll with "Jump to newest", cell selection with
 * the cell bar, arrow-key navigation, the row-actions toggle, Select mode (a checkbox per row
 * for the bulk marks), the reason picker after a keep or cut, marking one cell wrong from the
 * cell bar, and on small screens the
 * bottom dock: Export moves next to the decision strip in a fixed bar that never covers rows.
 *
 * window.sjWorkbook = { connect(), applyState(html) }   (The search and row actions swap
 * #wb-state via HTMX, with marked rows out of band; this file picks the change up on
 * htmx:afterSettle and reconnects when the search goes live.) Every row is on the page, cut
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

  // Same as _grid_row.tpl.php: Keep toggles (a kept row's ✓ clears it); a cut row's ✕ is Restore.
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
    if (row.check) tr.setAttribute('data-check', row.check);
    if (row.evidence && row.evidence.quote) tr.setAttribute('data-evidence', row.evidence.quote);
    if (row.code) tr.setAttribute('data-code', row.code);
    if (row.cell_marks) tr.setAttribute('data-cell-marks', JSON.stringify(row.cell_marks));
    if (row.cell_hist) tr.setAttribute('data-cell-hist', JSON.stringify(row.cell_hist));
    if (row.state === 'kept') tr.classList.add('kept');
    if (row.state === 'cut') tr.classList.add('cut');
    if (num === undefined && !reduce) tr.classList.add('fresh');
    var rh = document.createElement('td'); rh.className = 'rh'; rh.textContent = num === undefined ? String(nextRow++) : num;
    if (row.reason) rh.title = 'Why: ' + row.reason;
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
      if (m) {
        c.classList.add('mk');
        if (c.classList.contains('miss')) c.setAttribute('aria-label', 'missing, marked wrong');
        else c.title = 'Marked wrong, left out: ' + c.title;
      }
      tr.appendChild(c);
    });
    if (row.sources != null) { var ns = document.createElement('td'); ns.className = 'nsrc'; ns.textContent = String(row.sources); tr.appendChild(ns); }
    tr.appendChild(td(row.source_host || '', 'src'));
    var act = document.createElement('td'); act.className = 'act';
    var ra = document.createElement('span'); ra.className = 'ra';
    var kept = row.state === 'kept';
    ra.appendChild(markButton(row, kept ? 'clear' : 'keep', 'Keep', '✓', kept));
    ra.appendChild(row.state === 'cut' ? markButton(row, 'clear', 'Restore', '↺') : markButton(row, 'cut', 'Cut', '✕', false));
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
    var added = 0, inserted = [];
    rows.forEach(function (row) {
      if (body.querySelector('tr[data-row-id="' + cssEscape(row.id) + '"]')) return;
      inserted.push(body.insertBefore(rowEl(row), body.querySelector('tr.ghost')));
      if (!row.check && row.state !== 'cut') added++;   // a cut row, or one needing a check, is no result: not counted as found
    });
    if (inserted.length) rowsChanged(inserted);
    if (!added) return;
    var countEl = $('wb-count');
    if (countEl) setCount(countEl, (parseInt(countEl.textContent.replace(/,/g, ''), 10) || 0) + added);
    var done = body.querySelectorAll('tr[data-complete="1"]:not(.cut):not([data-check])').length;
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
      old.replaceWith(tr);
      changed.push(tr);
      if (picked) { var p = tr.querySelector('td.rh .pick'); if (p) p.checked = true; }
      if (col >= 0) select(after[col], true);
    });
    var done = body.querySelectorAll('tr[data-complete="1"]:not(.cut):not([data-check])').length;
    if (!onPass && $('wb-complete')) $('wb-complete').textContent = fmt(done);
    rowsChanged(changed);
  }

  // Rows a merge folded into another row (which comes as a row update): they leave the grid.
  // The row-count cursor is unchanged (a removed row keeps its place in the arrival order).
  function removeRows(ids) {
    var body = $('wb-rows'); if (!body) return;
    var gone = 0;
    ids.forEach(function (id) {
      var tr = body.querySelector('tr[data-row-id="' + cssEscape(id) + '"]');
      if (!tr) return;
      if (selected && selected.parentElement === tr) selected = null;
      if (!tr.classList.contains('cut') && !tr.hasAttribute('data-check')) gone++;
      tr.remove();
    });
    rowsChanged([]);
    if (!gone || onPass) return;
    var countEl = $('wb-count');
    if (countEl) setCount(countEl, Math.max(0, (parseInt(countEl.textContent.replace(/,/g, ''), 10) || 0) - gone));
    var done = body.querySelectorAll('tr[data-complete="1"]:not(.cut):not([data-check])').length;
    if ($('wb-complete')) $('wb-complete').textContent = fmt(done);
  }

  function setCount(el, n) { if (el) el.textContent = fmt(n); }
  // Rows added, changed or removed: the row views (wb-filters.js) show or hide them and count again.
  function rowsChanged(trs) { root.dispatchEvent(new CustomEvent('sj:rows', { detail: { rows: trs } })); }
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
      var check = tr.getAttribute('data-check') || '';
      var reason = tr.getAttribute('data-reason') || (tr.hasAttribute('data-check') ? 'needs a check: ' + (/^[A-Z][a-z]/.test(check) ? check.charAt(0).toLowerCase() + check.slice(1) : check) : '');   // after the colon, a sentence's first word (an acronym kept)
      // A row named a user of what the request is about: the page's own words, quoted (its evidence).
      var evidence = tr.getAttribute('data-evidence') || '';
      why.textContent = reason ? 'Why: ' + reason : (evidence ? 'Evidence: \u201c' + evidence + '\u201d' : '');
      why.hidden = !reason && !evidence;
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
    var bulk = $('wb-bulk');
    // Kept under a hold while the search plans (sj.js sjHold), put back with it.
    if (bulk) bulk.querySelectorAll('button[type="submit"]').forEach(function (b) { if (window.sjHold) window.sjHold.disable(b, n === 0); else b.disabled = n === 0; });
  }
  function setSelecting(on) {
    selecting = on;
    var wb = $('wb'); if (wb) wb.classList.toggle('selecting', on);
    var btn = root.querySelector('[data-select-mode]'); if (btn) btn.setAttribute('aria-pressed', String(on));
    if ($('wb-bulk')) $('wb-bulk').hidden = !on;
    syncPicks();
  }
  // The small menu beside Pause closes on an outside click or Escape.
  document.addEventListener('click', function (e) {
    root.querySelectorAll('details.ctl-more[open]').forEach(function (d) { if (!d.contains(e.target)) d.open = false; });
  });
  root.addEventListener('keydown', function (e) {
    var d = e.key === 'Escape' && e.target.closest && e.target.closest('details.ctl-more[open]');
    if (d) { d.open = false; var s = d.querySelector('summary'); if (s) s.focus(); }
  });
  root.addEventListener('change', function (e) { if (e.target.classList && e.target.classList.contains('pick')) syncPicks(); });

  // ---- the reason picker after a keep or cut ----
  // Clicking ✓ or ✕ saves the mark right away, then a small picker asks why: the reasons as chips
  // (a cut: five; a keep: Verified) and an optional note. A chip saves its reason with the note at
  // once (the same mark again, with codes[id] and reasons[id]); Other waits for the note. Enter or
  // leaving the picker saves what was given; Esc skips. A row the view would hide now (a cut on
  // Found) stays in view (struck through) until the question is answered.
  var REASONS = {
    cut: [['wrong_entity', 'Not what I asked for'], ['not_entity', 'Not an entry', 'A category, a directory or a list page, not an entry'],
      ['outside_area', 'Outside the area'], ['duplicate', 'Duplicate'], ['other', 'Other']],
    keep: [['verified', 'Verified', 'You checked its values']]
  };
  var why = null;   // { id, mark, shown, code }
  var whyPost = null;   // the reason POST in flight (a later mark waits for it, so the two never race)
  function postWhy(id, mark, text, code) {
    var vals = { 'ids[]': id, mark: mark };
    vals['reasons[' + id + ']'] = text;
    if (code) vals['codes[' + id + ']'] = code;
    var done = function () { if (whyPost === p) whyPost = null; };
    var p = whyPost = Promise.resolve(htmx.ajax('POST', '/datasets/' + encodeURIComponent(root.getAttribute('data-dataset')) + '/rows/mark',
      { values: vals, target: '#wb-state', swap: 'outerHTML' })).then(done, done);
  }
  // Focus goes back to the button that opened the picker (or what took its place once the row came back).
  var refocus = null;   // { id, label }
  function focusBack() {
    if (!refocus) return;
    var row = $('r-' + refocus.id);
    var b = row && !row.hidden && (row.querySelector('.ra button[aria-label="' + refocus.label + '"]') || row.querySelector('.ra button'));
    (b || $('wb-gridbox') || root).focus();
  }
  function closeWhy(tr, commit, code) {
    var w = why; why = null;
    if (!w) return;
    refocus = { id: w.id, label: w.label || '' };
    var input = tr && tr.querySelector('.why-in');
    var text = input ? input.value.trim() : '';
    var box = tr && tr.querySelector('.why-box');
    if (box) box.parentNode.removeChild(box);
    if (tr) { tr.classList.remove('why-open'); rowsChanged([tr]); }   // answered: the view may hide it now
    code = code || w.code || '';
    if (commit && (text || code)) { postWhy(w.id, w.mark, text, code); focusBack(); return; }
    focusBack();
    refocus = null;
  }
  function openWhy(tr) {
    if (!why || why.shown || !tr) return;
    var act = tr.querySelector('td.act'); if (!act) return;
    why.shown = true;
    var box = document.createElement('div'); box.className = 'why-box';
    box.setAttribute('role', 'group'); box.setAttribute('aria-label', why.mark === 'cut' ? 'Why cut it?' : 'Why keep it?');
    var head = document.createElement('p'); head.className = 'why-h';
    head.textContent = why.mark === 'cut' ? 'Why cut it? (optional)' : 'Checked it? (optional)';
    box.appendChild(head);
    var chips = document.createElement('div'); chips.className = 'why-chips';
    var input = document.createElement('input');
    (REASONS[why.mark] || []).forEach(function (r) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'why-c'; b.textContent = r[1];
      b.setAttribute('data-code', r[0]); b.setAttribute('aria-pressed', 'false');
      if (r[2]) b.title = r[2];
      b.addEventListener('click', function (e) {
        e.preventDefault(); e.stopPropagation();
        if (r[0] === 'other') {   // Other: the note says why
          if (why) why.code = 'other';
          b.setAttribute('aria-pressed', 'true');
          input.placeholder = 'Say why, then press Enter';
          input.focus();
          return;
        }
        closeWhy(tr, true, r[0]);
      });
      chips.appendChild(b);
    });
    box.appendChild(chips);
    input.type = 'text'; input.className = 'why-in'; input.maxLength = 300;
    input.placeholder = 'Add a note (optional)'; input.setAttribute('aria-label', 'Note (optional)');
    input.autocomplete = 'off';
    box.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && e.target === input) { e.preventDefault(); e.stopPropagation(); closeWhy(tr, true); }
      else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); input.value = ''; if (why) why.code = ''; closeWhy(tr, false); }
    });
    // Leaving the picker (not moving within it) saves what was given.
    box.addEventListener('focusout', function (e) {
      if (e.relatedTarget && box.contains(e.relatedTarget)) return;
      setTimeout(function () { if (why && box.isConnected && !box.contains(document.activeElement)) closeWhy(tr, true); }, 0);
    });
    box.appendChild(input);
    act.appendChild(box);
    tr.classList.add('why-open');
    // Near the bottom of the grid it opens upward, so it is never cut off.
    var gb = $('wb-gridbox');
    if (gb) { var g = gb.getBoundingClientRect(), r = tr.getBoundingClientRect(); if (r.bottom + box.offsetHeight > g.bottom && r.top - box.offsetHeight > g.top) box.classList.add('up'); }
    var first = chips.querySelector('button'); (first || input).focus();
  }
  var replaying = null;   // a mark click held back until the pending reason has been saved
  root.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.ra button[hx-vals]');
    if (!b) return;
    var v; try { v = JSON.parse(b.getAttribute('hx-vals')); } catch (err) { return; }
    var id = v['ids[]'];
    if (replaying === b) replaying = null;
    else {
      // Marking another row while a reason is open: save the reason once, then send the new mark.
      if (why) closeWhy($('r-' + why.id), true);
      if (whyPost) {
        e.stopPropagation(); e.preventDefault();
        replaying = b;
        whyPost.then(function () { if (replaying === b) b.click(); });
        return;
      }
    }
    if (id && (v.mark === 'keep' || v.mark === 'cut')) why = { id: id, mark: v.mark, shown: false, code: '', label: b.getAttribute('aria-label') || '' };
  }, true);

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

  // An out-of-band row swap (a keep/cut) replaces the <tr>: keep its row number, keep it out of view if it was, tell the views.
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
    if (why && !why.shown) openWhy($('r-' + why.id));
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
    var back = lastHead && document.querySelector('#wb-head [data-menu-target="' + lastHead + '"]');
    if (back) back.focus();
  });

  // ---- export menu ----
  var exportMenu = $('export-menu');
  function exportQuery(fmt) {
    var c = exportMenu.querySelector('[data-export-complete]');
    // The "Needs a check" view exports its own rows (view=check): the default export leaves them out (RowChecks).
    return '?format=' + fmt + (c && c.checked ? '&complete=1' : '') + (root.getAttribute('data-view-now') === 'check' ? '&view=check' : '');
  }
  function syncExport() {
    if (!exportMenu) return;
    var s = stateEl(), n, done;
    if (s) { n = parseInt(s.getAttribute('data-count'), 10) || 0; done = parseInt(s.getAttribute('data-complete'), 10) || 0; }
    else { n = parseInt(exportMenu.getAttribute('data-count'), 10) || 0; done = parseInt(exportMenu.getAttribute('data-complete'), 10) || 0; }
    var only = exportMenu.querySelector('[data-export-complete]').checked;
    var body = $('wb-rows');
    var shown = root.getAttribute('data-view-now') === 'check' && body ? body.querySelectorAll('tr[data-check]:not(.cut)' + (only ? '[data-complete="1"]' : '')).length : (only ? done : n);
    var noun = shown === 1 ? ' row' : ' rows';
    $('export-note').textContent = isActive() ? 'Exports the ' + fmt(shown) + noun + ' so far' : 'Exports all ' + fmt(shown) + noun;
    exportMenu.querySelector('[data-export-n]').textContent = fmt(shown) + noun;
    exportMenu.querySelector('[data-export-cn]').textContent = fmt(done);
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
    exportMenu.addEventListener('change', function (e) { if (e.target.matches('[data-export-complete]')) syncExport(); });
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
