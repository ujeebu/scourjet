/* The command center (spec 6.4; _cc.tpl.php): a fixed frame on the left, the feed, the buttons and the prompt.
 *
 * - The frame stays put: it starts below the top bar while that is in view (--cc-top) and reaches the window's foot. On a
 *   desktop the page itself never scrolls (only the table does, sj.css), so --cc-top holds.
 *   The fold button folds it to a rail and back; the choice is kept for the person (POST /settings/ui panel_open).
 * - On a phone (880 px and narrower) it is the main screen; "Table · N" shows the rows, "Command center" comes back.
 * - The feed opens on its newest item. When the search's state moves on (a run starts or ends, a plan waits, a note is
 *   used), it is rendered again from the server (GET /feed); a running run's block shows its newest lines live, and
 *   "Show the log" opens that run's lines in Activity's Full log, over the table (activity-log.js).
 * - The prompt grows from two lines to six; Enter sends, Shift+Enter adds a line. A reply arrives in the feed; the words
 *   leave the prompt as they are sent, and come back after a refusal or a failed send (cc-echo.js). A "/" at the start opens the command list
 *   (role listbox, the prompt's aria-activedescendant follows Up and Down; Enter or Tab picks, Escape closes); a
 *   command runs what its button runs, and one that is not valid now goes to the server, which says why.
 * - An answer's links filter the table; a question's options send that answer.
 * - "/" from outside a text field puts the focus in the prompt, unless turned off in Settings.
 */
(function () {
  'use strict';
  var cc = document.getElementById('cc');
  var view = document.getElementById('workbook');
  if (!cc || !view) return;
  var feed = document.getElementById('cc-feed');
  var form = document.getElementById('cmp-form');
  var ta = document.getElementById('cmp-text');
  var list = document.getElementById('cmp-cmds');
  var cmds = [];
  try { cmds = JSON.parse(cc.getAttribute('data-cmds') || '[]'); } catch (e) { cmds = []; }
  var phoneMq = window.matchMedia ? window.matchMedia('(max-width: 880px)') : { matches: false };
  function phone() { return phoneMq.matches; }

  // ---- the frame: below the top bar, folded or not ----
  var topBar = document.querySelector('header.top');
  var raf = 0;
  function place() {
    raf = 0;
    var t = topBar ? Math.max(0, topBar.getBoundingClientRect().bottom) : 0;
    document.documentElement.style.setProperty('--cc-top', t + 'px');
    var vv = window.visualViewport;
    document.documentElement.style.setProperty('--cc-vh', (vv ? vv.height + vv.offsetTop : window.innerHeight) + 'px');
  }
  function onViewport() { if (!raf) raf = requestAnimationFrame(place); }
  window.addEventListener('scroll', onViewport, { passive: true });
  window.addEventListener('resize', onViewport);
  if (window.visualViewport) window.visualViewport.addEventListener('resize', onViewport);
  place();

  function folded() { return view.classList.contains('cc-folded'); }
  function setFolded(f, save) {
    view.classList.toggle('cc-folded', f);
    cc.querySelectorAll('[data-cc-fold]').forEach(function (b) { b.setAttribute('aria-expanded', String(!f)); });
    if (save) {
      var body = new URLSearchParams(); body.set('panel_open', f ? '0' : '1');
      var h = window.sjCsrfHeaders ? window.sjCsrfHeaders({ 'Content-Type': 'application/x-www-form-urlencoded' }) : { 'Content-Type': 'application/x-www-form-urlencoded' };
      try { fetch('/settings/ui', { method: 'POST', headers: h, body: body.toString(), credentials: 'same-origin', keepalive: true }).catch(function () {}); } catch (err) { /* offline */ }
    }
  }
  // A phone shows the command center or the table, one at a time; the one shown stays across the page's own reloads
  // in this tab (a column the planner added reloads it), never longer.
  var tableKey = 'sj.cc.table.' + (view.getAttribute('data-dataset') || '');
  function showTable(on) {
    view.classList.toggle('cc-table-view', on);
    var t = cc.querySelector('[data-cc-table]'); if (t) t.setAttribute('aria-expanded', String(on));
    try { if (on) sessionStorage.setItem(tableKey, '1'); else sessionStorage.removeItem(tableKey); } catch (e) { /* storage unavailable */ }
    window.scrollTo(0, 0);
  }
  try { if (sessionStorage.getItem(tableKey) === '1') view.classList.add('cc-table-view'); } catch (e) { /* storage unavailable */ }
  function show() {
    if (phone()) { if (view.classList.contains('cc-table-view')) showTable(false); }
    else if (folded()) setFolded(false, true);
  }
  function tableView() { return view.classList.contains('cc-table-view'); }
  window.sjCc = {
    show: show, focus: focusPrompt, phone: phone,
    // The palette's words for the switch, and the switch: fold or show the frame; on a phone, the rows or the command center.
    toggleName: function () { return phone() ? (tableView() ? 'Show the command center' : 'Show the table') : (folded() ? 'Show the command center' : 'Fold the command center'); },
    toggle: function () { if (phone()) showTable(!tableView()); else setFolded(!folded(), true); },
    hasLog: function () { return !!feed.querySelector('[data-cc-log]'); },
    openLog: function () {
      var all = feed.querySelectorAll('[data-cc-log]'), b = all[all.length - 1];
      if (b) openRunLog(b);
    }
  };

  // "Skip to the command center" (the layout's second skip link) lands in the prompt.
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a.skip[href="#cc"]');
    if (a) { e.preventDefault(); focusPrompt(); }
  });
  function focusPrompt() {
    show();
    if (window.sjDetails && window.sjDetails.isOpen() && phone()) window.sjDetails.close();
    ta.focus({ preventScroll: true });
  }

  // ---- the feed ----
  function atEnd() { return feed.scrollTop + feed.clientHeight >= feed.scrollHeight - 24; }
  function toEnd() { feed.scrollTop = feed.scrollHeight; }
  toEnd();
  var refreshing = false, again = false;
  function refresh() {
    if (refreshing) { again = true; return; }   // once this one is in, the feed comes once more (the state moved meanwhile)
    refreshing = true; again = false;
    fetch(feed.getAttribute('data-feed'), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error(String(r.status))); })
      .then(function (html) {
        if (feed.contains(document.activeElement) && document.activeElement.closest('[data-plan-card] .editing')) return;   // never under an open editor
        // Nor over questions being answered while the search still waits on them: the answers picked or typed so far stay.
        var qs = feed.querySelector('[data-pc-questions]');
        if (qs && html.indexOf('data-pc-questions') !== -1 && (qs.contains(document.activeElement) || qs.querySelector('input:checked')
          || Array.prototype.some.call(qs.querySelectorAll('input[type="text"]'), function (t) { return t.value.trim() !== ''; }))) return;
        // Where the reader is stays (read as the feed is now, not as it was when this was asked).
        var end = atEnd(), top = feed.scrollTop;
        feed.innerHTML = html;
        releasePills();   // the status and the card it speaks of, in the same step
        if (window.htmx) window.htmx.process(feed);
        if (end) toEnd(); else feed.scrollTop = top;
        // Said on the document (preflight C1): what follows the feed's blocks puts its own back (cc-spend-live.js).
        document.dispatchEvent(new CustomEvent('sj:feed-refresh'));
      }, function () {})
      .then(function () { refreshing = false; releasePills(); if (again) refresh(); });
  }
  // The status says what the feed shows (Simo, 2026-12-10: "Plan ready" showed before the plan did, its card taking a few
  // seconds to draw): when the state moves on to a plan or question waiting that the feed has not got yet, the two status
  // pills keep what they said until the feed comes.
  // A pill held carries data-held; the state drawn again puts a new one in its place, whose words are kept as the real ones.
  function pills() { return [document.getElementById('cc-pill'), document.querySelector('#wb-state > .st')]; }
  function pillsNow() { return pills().map(function (p) { return p ? { t: p.textContent, c: p.className } : null; }); }
  var shownPills = pillsNow(), heldPills = null;
  function holdPills() {
    heldPills = heldPills || [null, null];
    pills().forEach(function (p, i) {
      if (!p || p.hasAttribute('data-held')) return;   // the one held still: nothing new from the server
      heldPills[i] = { t: p.textContent, c: p.className };
      if (shownPills[i]) { p.textContent = shownPills[i].t; p.className = shownPills[i].c; }
      p.setAttribute('data-held', '1');
    });
  }
  function releasePills() {
    if (!heldPills) return;
    var real = heldPills; heldPills = null;
    pills().forEach(function (p, i) {
      if (!p || !p.hasAttribute('data-held')) return;
      if (real[i]) { p.textContent = real[i].t; p.className = real[i].c; }
      p.removeAttribute('data-held');
    });
    shownPills = pillsNow();
  }
  // What the feed shows of the state: its status, its run, a plan or question waiting, planning's step. When it moves
  // on, the feed comes again.
  function feedKey() {
    var s = document.getElementById('wb-state');
    if (!s) return '';
    var run = document.getElementById('wb-run'), steps = s.querySelector('.steps');
    return [s.getAttribute('data-status'), run ? run.textContent : '', s.getAttribute('data-plan-waits'), steps ? steps.getAttribute('aria-label') : ''].join('|');
  }
  var shownKey = feedKey();
  document.addEventListener('sj:state', function () {
    var k = feedKey(), s = document.getElementById('wb-state');
    if (k !== shownKey) {
      shownKey = k;
      if (s && s.getAttribute('data-plan-waits') === '1' && !feed.querySelector('[data-plan-card]')) holdPills();
      else if (!heldPills) shownPills = pillsNow();
      refresh();
    } else if (heldPills) holdPills();   // the state drawn again while the feed comes: its words held too
    else shownPills = pillsNow();
  });
  // Something changed the feed's items without moving the state (a note deleted: cc-note-delete.js): it comes again.
  document.addEventListener('sj:feed-stale', refresh);
  // A running run's newest lines, live (the stream's activity frames); planning's steps as they come; a line of a run
  // the feed has no block for yet (the next run started): the feed comes again.
  function planningStep(line) {
    var p = feed.querySelector('[data-cc-planning] span:last-child');
    if (p && line && line.msg) p.textContent = 'Planning · ' + String(line.msg);
  }
  document.addEventListener('sj:log', function (e) {   // the stream's log frames: planning's steps (no run yet)
    if (e.detail && String(e.detail.key || '').indexOf('planning-') === 0) planningStep(e.detail);
  });
  document.addEventListener('sj:activity', function (e) {
    var line = e.detail && e.detail.log;
    if (!line) return;
    var key = String(line.key || '');
    if (key.indexOf('planning-') === 0) { planningStep(line); return; }
    var box = document.getElementById('cc-run-' + key), ul = box && box.querySelector('[data-cc-lines]');
    if (!box && line.run && key.indexOf('assist-') !== 0) { refresh(); return; }
    if (!ul || ul.querySelector('li[data-seq="' + line.seq + '"]')) return;
    var end = atEnd();
    // The step that was going has its result (or another step started): its live line goes, no row of its own.
    ul.querySelectorAll('li.step-now').forEach(function (l) { l.remove(); });
    var li = document.createElement('li');
    li.setAttribute('dir', 'auto'); li.setAttribute('data-seq', String(line.seq));
    if (line.err) li.className = 'err';
    var msg = String(line.msg || '');
    li.textContent = msg.length > 140 ? msg.slice(0, 139) + '…' : msg;
    if (/\.started$/.test(String(line.kind || '')) && line.ts) {
      li.className = 'step-now'; li.setAttribute('data-since', String(line.ts));
      var sp = document.createElement('span'); sp.className = 'spin'; sp.setAttribute('aria-hidden', 'true');
      li.insertBefore(sp, li.firstChild);
    }
    ul.appendChild(li);
    if (window.sjSince) window.sjSince();
    while (ul.children.length > 3) ul.removeChild(ul.firstChild);
    if (end) toEnd();
  });
  // A running run's new rows as the table has them (the stream's run_rows frames): its block's "N new rows so far".
  document.addEventListener('sj:run-rows', function (e) {
    var f = e.detail || {}, box = document.getElementById('cc-run-' + String(f.run || ''));
    var el = box && box.querySelector('[data-cc-run-rows]'), n = Number(f.rows);
    if (!el || !isFinite(n)) return;
    el.textContent = n.toLocaleString('en-US') + (n === 1 ? ' new row' : ' new rows');
  });
  // "Show the log": the run's lines in Activity's Full log, over the table (activity-log.js): too long for the feed.
  function openRunLog(btn) {
    if (window.sjActivityLog) window.sjActivityLog.open(btn.getAttribute('data-cc-log') || '', btn);
  }

  // ---- the table, filtered by an answer's link ----
  function cellIndex(name) {
    var ths = Array.prototype.slice.call(document.querySelectorAll('#wb-head tr.names th'));
    for (var i = 0; i < ths.length; i++) { if ((ths[i].getAttribute('data-col') || '').toLowerCase() === String(name).toLowerCase()) return i; }
    return -1;
  }
  function matches(tr, f) {
    if (Array.isArray(f.ids) && f.ids.indexOf(tr.getAttribute('data-row-id')) === -1) return false;
    if (typeof f.complete === 'boolean' && (tr.getAttribute('data-complete') === '1') !== f.complete) return false;
    if (f.column) {
      var i = cellIndex(f.column), td = i >= 0 ? tr.children[i] : null, v = td ? td.textContent.trim() : '';
      if (typeof f.empty === 'boolean' && (v === '') !== f.empty) return false;
      if (f.equals != null && v.toLowerCase() !== String(f.equals).toLowerCase()) return false;
      if (f.contains != null && v.toLowerCase().indexOf(String(f.contains).toLowerCase()) === -1) return false;
    }
    return true;
  }
  // The answer's rows among the Found ones: the row views show them (wb-filters.js, sj:only), and say how many of how many.
  function pressView(v) { var b = document.querySelector('#wb .wb-filters [data-view="' + v + '"]'); if (b) { b.hidden = false; b.click(); } return b; }
  function filterTable(f) {
    var ask = { match: function (tr) { return matches(tr, f); }, shown: 0, of: 0 };
    view.dispatchEvent(new CustomEvent('sj:only', { detail: ask }));
    var note = document.getElementById('cc-filtered');
    if (!note) {
      note = document.createElement('p');
      note.id = 'cc-filtered'; note.className = 'msg info act'; note.setAttribute('role', 'status');
      var msgs = document.getElementById('wb-msgs'); if (msgs) msgs.appendChild(note);
    }
    note.textContent = '';
    note.appendChild(document.createTextNode('Showing ' + ask.shown.toLocaleString('en-US') + ' of ' + ask.of.toLocaleString('en-US') + (ask.of === 1 ? ' row' : ' rows') + ', as the answer asked. '));
    var all = document.createElement('button'); all.type = 'button'; all.className = 'textbtn'; all.textContent = 'Show all rows'; all.setAttribute('data-cc-unfilter', '');
    note.appendChild(all);
    note.hidden = false;
    if (phone()) showTable(true);
  }
  function unfilter() {
    var note = document.getElementById('cc-filtered'); if (note) note.remove();
    view.dispatchEvent(new CustomEvent('sj:only', { detail: { match: null } }));
  }
  // Another view picked: the answer's filter is over, and its line goes.
  view.addEventListener('sj:view', function () { var note = document.getElementById('cc-filtered'); if (note) note.remove(); });

  // ---- the prompt ----
  var MAX_LINES = 6;
  function grow() {
    ta.style.height = 'auto';
    var cs = getComputedStyle(ta), line = parseFloat(cs.lineHeight) || 20;
    var pad = parseFloat(cs.paddingTop) + parseFloat(cs.paddingBottom);
    ta.style.height = Math.max(line * 2 + pad, Math.min(ta.scrollHeight, line * MAX_LINES + pad)) + 'px';
  }
  function setText(v) { ta.value = v; grow(); ta.focus(); ta.setSelectionRange(v.length, v.length); syncList(); }
  function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
  // The views and the always-valid commands; the rest are valid where their button is on screen.
  var VIEWS = ['plan', 'columns', 'sources', 'runs', 'setup', 'activity'];
  function chip(name) { return document.querySelector('#wb-chips [data-cmd="' + name + '"]'); }
  function count() { var s = document.getElementById('wb-state'); return s ? +s.getAttribute('data-count') || 0 : 0; }
  function startOver() { return document.querySelector('.cc-more form[action$="/start-over"] button'); }
  function valid(name) {
    if (name === 'help' || name === 'add' || VIEWS.indexOf(name) !== -1) return true;
    if (name === 'duplicates') return count() >= 2;
    if (name === 'restart') return !!startOver();
    if (name === 'notes') return !!feed.querySelector('.cc-chip');
    return !!chip(name);
  }
  // While a change is on its way (sj.js sjHold) a command that changes the search is not run here: it goes on to the send,
  // which waits too, and the words stay in the prompt.
  function holding() { return !!(window.sjHold && window.sjHold.reason()); }
  // "/add Name": the column is added where the Columns pane adds one (wb-add-column.js).
  function addColumn(name) {
    if (holding()) return false;
    document.dispatchEvent(new CustomEvent('sj:add-column', { detail: { name: name.slice(0, 60) } }));
    return true;
  }
  // What a command does here: its button's own form, a view over the table, a column added.
  function run(name, rest) {
    if (name === 'add') { if (!rest) { setText('/add '); return true; } return addColumn(rest); }
    if (VIEWS.indexOf(name) !== -1) { if (window.sjDetails) window.sjDetails.open(name, ta); return true; }
    if (name === 'duplicates') { if (window.sjDetails) window.sjDetails.open('duplicates', ta); return true; }   // as Review on the duplicates line
    if (name === 'notes') { var n = feed.querySelectorAll('.cc-chip'); if (n.length) n[n.length - 1].scrollIntoView({ block: 'center' }); return true; }
    if (name === 'restart') { var so = startOver(); if (so && !so.disabled) so.click(); return !!so && !so.disabled; }
    var c = chip(name);
    if (!c || c.disabled) return false;
    c.click();
    return true;
  }
  var active = -1, shown = [];
  function parse(v) {
    var m = /^\/(\S*)(?:\s+([\s\S]*))?$/.exec(v);
    return m ? { word: m[1].toLowerCase(), rest: (m[2] || '').trim(), spaced: /\s/.test(v) } : null;
  }
  function syncList() {
    var p = parse(ta.value);
    list.textContent = ''; shown = [];
    if (!p || p.spaced) { closeList(); return; }
    cmds.forEach(function (c) {
      if (!valid(c.name) || c.slash.slice(1).indexOf(p.word) !== 0) return;
      var li = document.createElement('li');
      li.id = 'cmp-cmd-' + c.name; li.setAttribute('role', 'option'); li.setAttribute('aria-selected', 'false'); li.setAttribute('data-name', c.name);
      li.innerHTML = '<b>' + esc(c.slash) + '</b> <span>' + esc(c.what) + '</span> <small class="free">Free</small>';
      list.appendChild(li); shown.push(li);
    });
    if (!shown.length) { closeList(); return; }
    list.hidden = false;
    setActive(0);
  }
  function setActive(i) {
    active = i;
    shown.forEach(function (li, k) { li.setAttribute('aria-selected', k === i ? 'true' : 'false'); });
    if (i >= 0 && shown[i]) { ta.setAttribute('aria-activedescendant', shown[i].id); shown[i].scrollIntoView({ block: 'nearest' }); }
    else ta.removeAttribute('aria-activedescendant');
  }
  function closeList() { list.hidden = true; list.textContent = ''; shown = []; active = -1; ta.removeAttribute('aria-activedescendant'); }
  function pick(i) {
    var li = shown[i]; if (!li) return;
    var name = li.getAttribute('data-name');
    closeList();
    if (name === 'add') { setText('/add '); return; }
    ta.value = '/' + name;
    submit();
  }
  list.addEventListener('mousedown', function (e) { e.preventDefault(); });   // the prompt keeps the focus
  list.addEventListener('click', function (e) { var li = e.target.closest && e.target.closest('[role="option"]'); if (li) pick(shown.indexOf(li)); });
  function submit() { if (form.requestSubmit) form.requestSubmit(); else form.submit(); }
  ta.addEventListener('input', function () { grow(); syncList(); });
  ta.addEventListener('keydown', function (e) {
    if (!list.hidden && shown.length) {
      if (e.key === 'ArrowDown') { e.preventDefault(); setActive((active + 1) % shown.length); return; }
      if (e.key === 'ArrowUp') { e.preventDefault(); setActive((active - 1 + shown.length) % shown.length); return; }
      if (e.key === 'Enter' || e.key === 'Tab') { e.preventDefault(); pick(active < 0 ? 0 : active); return; }
      if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); closeList(); return; }
    }
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); submit(); }
  });
  // Every send (Enter, the send button, "Apply this change" sending it again) passes here first: a command valid now
  // runs here and posts nothing; anything else posts, and its reply comes into the feed.
  form.addEventListener('submit', function (e) {
    var v = ta.value.trim(), p = parse(v);
    if (p && p.word && p.word !== 'help' && valid(p.word) && run(p.word, p.rest)) {
      e.preventDefault(); e.stopImmediatePropagation();
      ta.value = ''; grow(); closeList();
      return;
    }
    if (!v) { e.preventDefault(); e.stopImmediatePropagation(); ta.focus(); return; }
    // An answer still on its way, the search planning, another change being saved: nothing is sent (Enter included), the
    // words stay, and the send button's title says why (sj.js sjHold).
    if (window.sjHold && window.sjHold.blocks(form, e.submitter)) {
      e.preventDefault(); e.stopImmediatePropagation();
      if (window.sjAnnounce) window.sjAnnounce(window.sjHold.reason());
      return;
    }
    toEnd();
  }, true);
  document.body.addEventListener('htmx:afterRequest', function (e) {
    if (!e.detail || e.detail.elt !== form || !e.detail.successful) return;
    // The prompt was emptied as it was sent, and a refusal gives its words back (cc-echo.js): nothing to clear here, so
    // what the person typed while the reply came is kept.
    var xs = feed.querySelectorAll('.cc-x'), x = xs.length ? xs[xs.length - 1] : null;
    var changed = x && x.querySelector('[data-cc-changed]');
    if (changed) markChanged(changed.getAttribute('data-cc-changed'));
    toEnd();
  });
  function markChanged(keys) {
    (keys || '').split(',').filter(Boolean).forEach(function (k) {
      var line = document.getElementById('pc-' + k);
      if (!line || line.classList.contains('changed')) return;
      line.classList.add('changed');
      var dt = line.querySelector('dt'); if (dt && !dt.querySelector('.pc-tag')) { var tag = document.createElement('span'); tag.className = 'pc-tag'; tag.textContent = 'Changed'; dt.appendChild(document.createTextNode(' ')); dt.appendChild(tag); }
    });
  }

  // ---- clicks: the frame's buttons, the menu, the feed ----
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    var fold = t.closest('[data-cc-fold]');
    if (fold) { e.preventDefault(); setFolded(!folded(), true); if (!folded()) ta.focus({ preventScroll: true }); else (cc.querySelector('.cc-rail [data-cc-fold]') || fold).focus(); return; }
    if (t.closest('[data-cc-table]')) { e.preventDefault(); showTable(true); var h = document.getElementById('wb-title'); if (h) { h.setAttribute('tabindex', '-1'); h.focus({ preventScroll: true }); } return; }
    if (t.closest('[data-cc-show]')) { e.preventDefault(); showTable(false); if (folded()) setFolded(false, true); ta.focus({ preventScroll: true }); return; }
    var c = t.closest('#wb-chips [data-cmd], .cc-more [data-cmd]');
    if (c && c.tagName === 'BUTTON' && c.type !== 'submit') {
      e.preventDefault();
      var more = c.closest('details'); if (more) more.open = false;
      run(c.getAttribute('data-cmd'), '');
      return;
    }
    var log = t.closest('[data-cc-log]');
    if (log) { e.preventDefault(); openRunLog(log); return; }
    var flt = t.closest('[data-cc-filter]');
    if (flt) { e.preventDefault(); var f = {}; try { f = JSON.parse(flt.getAttribute('data-cc-filter') || '{}'); } catch (err) { f = {}; } filterTable(f); return; }
    if (t.closest('[data-cc-unfilter]')) { e.preventDefault(); unfilter(); return; }
    var fill = t.closest('[data-cc-fill]');
    if (fill) { e.preventDefault(); focusPrompt(); setText(fill.getAttribute('data-cc-fill')); return; }
    var say = t.closest('[data-cc-say]');
    if (say) { e.preventDefault(); ta.value = say.getAttribute('data-cc-say'); grow(); submit(); return; }
    var opener = t.closest('[data-steer-open], a[href="#steer"], a[href="#wb-steer"], a[href="#composer"]');
    if (opener) { e.preventDefault(); focusPrompt(); return; }
  });
  if (/^#(steer|wb-steer|composer)$/.test(location.hash)) {
    setTimeout(function () { focusPrompt(); if (history.replaceState) history.replaceState(null, '', location.pathname + location.search); }, 0);
  }

  // ---- "/" from anywhere ----
  document.addEventListener('keydown', function (e) {
    if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey || e.defaultPrevented) return;
    if (cc.getAttribute('data-slash') === '0') return;
    var t = e.target;
    if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) return;
    if (document.querySelector('.modal-wrap:not([hidden]), .pal-wrap:not([hidden])')) return;
    e.preventDefault();
    focusPrompt();
  });

  // The counts on "Table · N" and in the table's heading follow the state.
  document.addEventListener('sj:state', function () {
    var s = document.getElementById('wb-state'); if (!s) return;
    document.querySelectorAll('[data-cc-count]').forEach(function (n) { n.textContent = Number(s.getAttribute('data-count') || 0).toLocaleString('en-US'); });
    document.querySelectorAll('[data-cc-complete]').forEach(function (n) { n.textContent = Number(s.getAttribute('data-complete') || 0).toLocaleString('en-US'); });
  });

  // ---- a search action shows its effect at once (snappy, 2026-12-10) ----
  // Proceed, Find more, Resume, Stop and Pause: the moment the request leaves, the two status pills say what is happening in
  // the button's own words (its busy label: "Starting", "Stopping", "Pausing") with the spinner, and Proceed's plan card
  // steps aside with its label in the feed. The answer draws the state again in their place. One that does not start it (an error, or the plan still
  // waiting) brings the card back as it was, the answer's message with it as before. The button itself takes no second
  // click meanwhile (sj.js busy states).
  var ACT = /\/search\/(approve|find-more|resume|stop|pause|skip-look|look|retry)$/;
  var acting = null;   // the request on its way: its form, the card it hid, its word, the pills as they were
  function showActing() {
    pills().forEach(function (p) {
      if (!p) return;
      p.className = 'st run';
      p.textContent = acting.word;
      var sp = document.createElement('span'); sp.className = 'spin'; sp.setAttribute('aria-hidden', 'true');
      p.insertBefore(sp, p.firstChild);
    });
  }
  function endActing(restore) {
    var a = acting; acting = null;
    if (!a) return;
    // Over the pills on the page now, by place: a state drawn while it was on its way (the same state) put new ones there.
    if (restore) { var now = pills(); a.pills.forEach(function (p, i) { if (p && now[i]) { now[i].innerHTML = p.html; now[i].className = p.cls; } }); }
    var s = document.getElementById('wb-state');
    if (a.card && (restore || (s && s.getAttribute('data-plan-waits') === '1'))) {
      a.card.hidden = false;
      feed.scrollTop = a.scroll;   // where the reader was, the card in its place
    }
  }
  document.addEventListener('htmx:beforeRequest', function (e) {
    var d = e.detail || {}, elt = d.elt, path = (d.requestConfig && d.requestConfig.path) || (elt && elt.getAttribute('hx-post')) || '';
    if (e.defaultPrevented || acting || !elt || elt.tagName !== 'FORM' || !ACT.test(path)) return;
    var ctl = elt.__sjReq && elt.__sjReq.ctl, s = document.getElementById('wb-state');
    var word = (ctl && ctl.getAttribute('data-busy')) || (/\/stop$/.test(path) ? 'Stopping' : /\/pause$/.test(path) ? 'Pausing' : 'Starting');
    acting = { elt: elt, card: /\/(approve|skip-look)$/.test(path) ? elt.closest('.cc-plan') || elt.closest('[data-plan-card]') : null, word: word.replace(/…$/, ''),
      scroll: feed.scrollTop,
      status: s ? s.getAttribute('data-status') : '', pills: pills().map(function (p) { return p ? { el: p, html: p.innerHTML, cls: p.className } : null; }) };
    showActing();
    if (acting.card) acting.card.hidden = true;
    // Heard on the form itself: an answer that replaced it (its region drawn again) tells no one up the document.
    elt.addEventListener('htmx:afterRequest', answered, { once: true });
  });
  function answered(e) {
    if (!acting || !e.detail || e.detail.elt !== acting.elt) return;
    if (!e.detail.successful) { endActing(true); return; }
    var a = acting;
    a.answered = true;
    // An answer that draws nothing (no state in it): the pills say again what they said.
    setTimeout(function () { if (acting === a) endActing(true); }, 1500);
  }
  // Setup's "Approve and run" (a plain form: the page that follows draws the state): the pills say it at once too.
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (e.defaultPrevented || acting || !(f instanceof HTMLFormElement) || f.hasAttribute('hx-post') || !/\/plans\/[^/]+\/approve$/.test(f.getAttribute('action') || '')) return;
    acting = { elt: f, card: null, word: 'Starting', scroll: feed.scrollTop, status: '', pills: [] };
    showActing();
  });
  document.addEventListener('sj:state', function () {
    if (!acting) return;
    // The answer is drawn, or the state moved on and drew the form away (its region came again): the state is the server's.
    if (acting.answered || !acting.elt.isConnected) { endActing(false); return; }
    var s = document.getElementById('wb-state');   // drawn again by the stream meanwhile, as it was: still on its way
    if (s && s.getAttribute('data-status') === acting.status) showActing();
  });

  grow();
})();
