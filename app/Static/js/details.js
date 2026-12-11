/* The search's views over the table (_details.tpl.php, spec 6.4): Plan, Sources, Columns, Runs, Setup and Activity.
 *
 * Opens from the command center's buttons and menu (cc.js calls window.sjDetails.open), any [data-details="view"]
 * control, an <a href="#details=view"> link and a #details={view} address (on load and on hashchange). Each open loads
 * the view fresh from the server into #details-pane (HTMX). Esc or the close button closes it and gives the focus back
 * to what opened it; the table fills the right again. Where a plan waits for its OK, Plan is the card in the command
 * center's feed, not a view: open('plan') shows that card instead.
 *
 * Also wires what arrives by HTMX swap: the plan card's line editors (in the feed or the view), the Setup view's controls
 * (keyword and seed URL tags, the column editor, show/hide toggles, its section nav), and the Log (Activity's Full log,
 * activity-log.js): long lines folded under Show more, Copy log and each line's copy button, "Show earlier lines", and
 * the live stream's lines added to it, each once.
 *
 * A view of ALIASES opens another view's pane at one of its sections: "duplicates" (Review on the workbook's duplicates
 * line, _state/dupes) is Setup at Duplicates, with the pairs to merge or dismiss.
 *
 * window.sjDetails = { open(view, from), close(), isOpen(), current() }
 */
(function () {
  'use strict';

  var sheet = document.getElementById('details');
  if (!sheet) return;
  var pane = document.getElementById('details-pane');
  var base = sheet.getAttribute('data-base') || '';
  var TABS = Array.prototype.map.call(sheet.querySelectorAll('[role="tab"][data-tab]'), function (t) { return t.getAttribute('data-tab'); });
  var current = null;
  var returnTo = null;
  // view => [the tab it opens, what its pane is asked for, the section shown]
  var ALIASES = { duplicates: ['setup', 'review=duplicates', 'ss-duplicates'] };
  var jumpAfter = null;   // the section to show once the pane asked for it has settled

  function tabButton(tab) { return sheet.querySelector('[role="tab"][data-tab="' + tab + '"]'); }

  function mark(tab) {
    current = tab;
    sheet.querySelectorAll('[role="tab"]').forEach(function (b) {
      var on = b.getAttribute('data-tab') === tab;
      b.setAttribute('aria-selected', String(on));
      b.tabIndex = on ? 0 : -1;
    });
    var btn = tabButton(tab);
    if (btn) {
      pane.setAttribute('aria-labelledby', btn.id);
      var title = document.getElementById('details-title'); if (title) title.textContent = btn.textContent;
      var row = btn.parentNode, l = btn.offsetLeft - row.offsetLeft, r = l + btn.offsetWidth;
      if (l < row.scrollLeft + 18) row.scrollLeft = Math.max(0, l - 18);
      else if (r > row.scrollLeft + row.clientWidth - 18) row.scrollLeft = r - row.clientWidth + 18;
    }
    if (/^#details=/.test(location.hash) && location.hash !== '#details=' + tab && window.history && history.replaceState) {
      history.replaceState(null, '', location.pathname + location.search + '#details=' + tab);
    }
  }

  function load(tab, alias) {
    mark(tab);
    var btn = tabButton(tab);
    var url = (btn && btn.getAttribute('hx-get')) || base + tab;
    if (alias) url += (url.indexOf('?') === -1 ? '?' : '&') + alias[1];
    jumpAfter = alias ? alias[2] : null;
    if (window.htmx) { window.htmx.ajax('GET', url, { target: '#details-pane', swap: 'innerHTML' }); return; }
    fetch(url, { headers: { 'HX-Request': 'true' } })
      .then(function (r) { return r.text(); })
      .then(function (html) { pane.innerHTML = html; wire(pane); jumpNow(); })
      .catch(function () {});
  }
  // The section an alias asked for, once its pane is there.
  function jumpNow() {
    var id = jumpAfter;
    jumpAfter = null;
    var sec = id && document.getElementById(id);
    if (sec && pane.contains(sec)) { jumpTo(sec); markNav(id); pinned = true; }
  }

  function isOpen() { return !sheet.hidden; }
  // The plan waiting for its OK lives in the feed (cc.js): its card is the Plan.
  function feedPlan() { return document.querySelector('#cc-feed #plan-card'); }

  function open(tab, from) {
    var alias = ALIASES[tab] || null;
    if (alias) tab = alias[0];
    if (TABS.indexOf(tab) === -1) tab = 'setup';
    if (tab === 'plan' && feedPlan()) {
      if (isOpen()) close();
      if (window.sjCc) window.sjCc.show();
      var card = feedPlan(); card.scrollIntoView({ block: 'start', behavior: 'auto' });
      var t = card.querySelector('#pc-title'); if (t) { t.setAttribute('tabindex', '-1'); t.focus({ preventScroll: true }); }
      return;
    }
    if (!isOpen()) returnTo = from || document.activeElement;
    sheet.hidden = false;
    document.body.classList.add('cc-view');
    load(tab, alias);
    var btn = tabButton(tab);
    if (btn) btn.focus({ preventScroll: true });
  }

  function close() {
    if (!isOpen()) return;
    var hadFocus = sheet.contains(document.activeElement);
    sheet.hidden = true;
    document.body.classList.remove('cc-view');
    current = null;
    if (/^#details=/.test(location.hash) && window.history && history.replaceState) history.replaceState(null, '', location.pathname + location.search);
    var back = returnTo && returnTo.isConnected && returnTo.getClientRects().length ? returnTo : document.getElementById('cmp-text');
    returnTo = null;
    if (back && hadFocus) back.focus();
  }

  function fromHash() {
    var m = /^#details=([a-z]+)$/.exec(location.hash);
    if (m) open(m[1]);
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t.closest) return;
    if (t.closest('[data-details-close]')) { e.preventDefault(); close(); return; }
    var trigger = t.closest('[data-details]');
    if (trigger && !sheet.contains(trigger)) { e.preventDefault(); open(trigger.getAttribute('data-details'), trigger); return; }
    var a = t.closest('a[href^="#details="]');
    if (a && !sheet.contains(a)) { e.preventDefault(); open(a.getAttribute('href').slice('#details='.length), a); return; }
    var tab = t.closest('#details [role="tab"]');
    if (tab) mark(tab.getAttribute('data-tab'));   // HTMX loads it (hx-get on the tab)
  });
  window.addEventListener('hashchange', fromHash);

  // Capture phase: runs before sj.js's confirm dialog closes itself on the same Esc.
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
      var confirmBox = document.getElementById('sj-confirm');
      if (confirmBox && !confirmBox.hidden) return;   // the confirm dialog owns this Esc
      var applyBox = document.getElementById('sj-apply');
      if (applyBox && applyBox.querySelector('[data-apply-form]')) return;   // so does Apply this change
      var pcOpen = document.querySelector('[data-pc-line].editing');
      if (pcOpen) { e.preventDefault(); closeLine(pcOpen, true); return; }   // a plan card line's editor closes first
      if (!isOpen()) return;
      var editing = pane.querySelector('[data-sgc].editing');
      if (editing) { e.preventDefault(); closeCard(editing, true); return; }   // a Setup group's form closes first
      e.preventDefault();
      close();
      return;
    }
    // The tabs: Left and Right move between them, Home and End to the first and last; Enter or Space shows one
    // (manual activation: each loads from the server). The roving tabindex follows the focus.
    var tab = e.target.closest && e.target.closest('#details [role="tab"]');
    if (tab && ['ArrowRight', 'ArrowLeft', 'Home', 'End'].indexOf(e.key) !== -1) {
      e.preventDefault();
      var i = TABS.indexOf(tab.getAttribute('data-tab'));
      var next = e.key === 'Home' ? TABS[0] : e.key === 'End' ? TABS[TABS.length - 1]
        : TABS[(i + (e.key === 'ArrowRight' ? 1 : TABS.length - 1)) % TABS.length];
      var b = tabButton(next);
      if (b) {
        sheet.querySelectorAll('[role="tab"]').forEach(function (x) { x.tabIndex = x === b ? 0 : -1; });
        b.focus();
        var row = b.parentNode;
        if (b.offsetLeft < row.scrollLeft || b.offsetLeft + b.offsetWidth > row.scrollLeft + row.clientWidth) b.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      }
    }
  }, true);

  // ---- Plan: the plan card (_plan_card.tpl.php), in the feed or the view ----
  // A line's pencil (or the line's words) opens its small editor in place and closes any other; Cancel, Done or Esc
  // closes it and puts focus back on the pencil. The card arrives whole after each save (HTMX), so nothing is kept here.
  function openLine(line) {
    var ed = line && line.querySelector('.pc-ed');
    if (!ed) return;
    document.querySelectorAll('[data-pc-line].editing').forEach(function (l) { if (l !== line) closeLine(l, false); });
    line.classList.add('editing');
    ed.hidden = false;
    var pen = line.querySelector('[data-pc-edit]'); if (pen) pen.setAttribute('aria-expanded', 'true');
    var first = ed.querySelector('input:not([type="hidden"]):not([disabled]), select, textarea');
    if (first) { first.focus(); if (first.select && first.type !== 'number') first.select(); }
  }
  function closeLine(line, back) {
    var ed = line.querySelector('.pc-ed');
    if (ed) ed.hidden = true;
    line.classList.remove('editing');
    var pen = line.querySelector('[data-pc-edit]');
    if (pen) { pen.setAttribute('aria-expanded', 'false'); if (back) pen.focus(); }
  }
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t.closest || !t.closest('[data-plan-card]')) return;
    var pen = t.closest('[data-pc-edit]');
    if (pen) { e.preventDefault(); var l = pen.closest('[data-pc-line]'); if (l.classList.contains('editing')) closeLine(l, true); else openLine(l); return; }
    var of = t.closest('[data-pc-edit-of]');
    if (of) { e.preventDefault(); openLine(document.getElementById(of.getAttribute('data-pc-edit-of'))); return; }
    var cancel = t.closest('[data-pc-cancel]');
    if (cancel) { e.preventDefault(); closeLine(cancel.closest('[data-pc-line]'), true); return; }
    var v = t.closest('[data-plan-card][data-editable] [data-pc-line]:not(.editing) .pc-v');
    if (v) { openLine(v.closest('[data-pc-line]')); }
  });
  // The questions ([data-pc-questions]): in each, an option or the person's own words (typing clears its option, picking an
  // option clears the words), and Continue once one is answered (one left unanswered keeps its best guess; none answered is
  // "Use your best guesses", its own button). While the answers are sent the card takes no other input: its questions inert,
  // its other button held, until the answer is in (the card is drawn again) or the request failed.
  function questionsReady(form) {
    var go = form.querySelector('[data-pc-continue]');
    if (!go) return;
    var one = Array.prototype.some.call(form.querySelectorAll('[data-pc-q]'), function (q) {
      var t = q.querySelector('input[type="text"]');
      return !!q.querySelector('input[type="radio"]:checked') || (t && t.value.trim() !== '');
    });
    if (!go.classList.contains('is-busy') && !form.hasAttribute('data-sending')) go.disabled = !one;
  }
  function sending(form, on) {
    if (on) form.setAttribute('data-sending', ''); else form.removeAttribute('data-sending');
    // Inert and disabled (the values went with the request already): no click, typing or script changes an answer meanwhile.
    form.querySelectorAll('fieldset').forEach(function (f) { f.inert = on; f.disabled = on; });
    form.querySelectorAll('button[type="submit"]').forEach(function (b) {
      if (on && !b.classList.contains('is-busy')) { b.setAttribute('aria-disabled', 'true'); b.setAttribute('data-held', ''); }
      if (!on && b.hasAttribute('data-held')) { b.removeAttribute('aria-disabled'); b.removeAttribute('data-held'); }
    });
    if (!on) questionsReady(form);
  }
  document.addEventListener('htmx:beforeRequest', function (e) {
    var f = e.detail && e.detail.elt;
    if (f && f.matches && f.matches('[data-pc-questions]') && !e.defaultPrevented) sending(f, true);
  });
  document.addEventListener('htmx:afterRequest', function (e) {
    var f = e.detail && e.detail.elt;
    if (f && f.matches && f.matches('[data-pc-questions]') && f.isConnected) sending(f, false);
  });
  // A held button takes no click while the answers are on their way.
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-pc-questions][data-sending] button');
    if (b) { e.preventDefault(); e.stopImmediatePropagation(); }
  }, true);
  document.addEventListener('input', function (e) {
    var t = e.target, form = t.closest && t.closest('[data-pc-questions]');
    if (!form) return;
    var q = t.closest('[data-pc-q]');
    if (q && t.type === 'text' && t.value.trim() !== '') q.querySelectorAll('input[type="radio"]').forEach(function (r) { r.checked = false; });
    if (q && t.type === 'radio') { var w = q.querySelector('input[type="text"]'); if (w) w.value = ''; }
    questionsReady(form);
  });
  function questionsAll(root) { (root || document).querySelectorAll('[data-pc-questions]').forEach(questionsReady); }
  questionsAll();
  document.addEventListener('htmx:afterSettle', function (e) { questionsAll(e.target); });
  document.addEventListener('sj:feed-refresh', function () { questionsAll(); });
  // A shown Plan view follows the search's state (planned again, Proceed).
  document.addEventListener('sj:state', function (e) {
    var d = e.detail || {};
    if (d.prev && d.prev !== d.status && isOpen() && current === 'plan') load('plan');
  });
  window.sjDetails = { open: open, close: close, isOpen: isOpen, current: function () { return current; } };

  // ---- Setup: summary first (_details_setup.tpl.php) ----
  // Edit opens just that group's form (in place; a bottom sheet below 640px, sj.css), and closes
  // any other one; Cancel, Esc or a tap beside the sheet puts the form back as it was, unsaved.
  // The short nav scrolls the pane to a section, keeping #details=setup in the address.
  function cardForm(card) { return card ? card.querySelector('.sgc-form') : null; }
  function openCard(card) {
    var form = cardForm(card);
    if (!form) return;
    pane.querySelectorAll('[data-sgc].editing').forEach(function (c) { if (c !== card) closeCard(c, false); });
    if (!card.__sjOrig) card.__sjOrig = form.innerHTML;
    card.classList.add('editing');
    form.hidden = false;
    var ed = card.querySelector('[data-sgc-edit]'); if (ed) ed.setAttribute('aria-expanded', 'true');
    var first = form.querySelector('input:not([type="hidden"]):not([disabled]), textarea:not([disabled]):not(.tags-src), select');
    if (first) first.focus({ preventScroll: window.matchMedia && window.matchMedia('(max-width: 640px)').matches });
  }
  function closeCard(card, back) {
    var form = cardForm(card);
    if (!form) return;
    if (card.__sjOrig != null) { form.innerHTML = card.__sjOrig; card.__sjOrig = null; wire(form); }
    form.hidden = true;
    card.classList.remove('editing');
    var ed = card.querySelector('[data-sgc-edit]');
    if (ed) { ed.setAttribute('aria-expanded', 'false'); if (back) ed.focus(); }
  }
  pane.addEventListener('click', function (e) {
    var t = e.target;
    if (!t.closest) return;
    var ed = t.closest('[data-sgc-edit]');
    if (ed) { e.preventDefault(); openCard(ed.closest('[data-sgc]')); return; }
    var cancel = t.closest('[data-sgc-cancel]');
    if (cancel) { e.preventDefault(); closeCard(cancel.closest('[data-sgc]'), true); return; }
    if (t.matches('[data-sgc].editing') && window.matchMedia && window.matchMedia('(max-width: 640px)').matches) { closeCard(t, true); return; }   // the scrim beside a phone's bottom sheet
    var nav = t.closest('[data-snav]');
    if (nav) {
      e.preventDefault();
      var to = pane.querySelector(nav.getAttribute('href'));
      if (to) jumpTo(to);
      markNav(nav.getAttribute('href').slice(1));
      pinned = true;   // the section asked for stays marked until the person scrolls on their own
    }
  });

  // The section nav stays on top of the pane (sticky, sj.css); a jump scrolls the pane only, by the
  // pane's own offset: scrollIntoView also scrolled the sheet around it, whose overflow is not a
  // scrollbar, so the tab row and the nav went out of view with no way back. Focus moves to the
  // section's heading, so the keyboard carries on from there.
  function jumpTo(sec) {
    var bar = pane.querySelector('.snav');
    var top = pane.scrollTop + sec.getBoundingClientRect().top - pane.getBoundingClientRect().top - (bar ? bar.offsetHeight : 0) - 6;
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    pane.scrollTo({ top: Math.max(0, top), behavior: reduce ? 'auto' : 'smooth' });
    var h = sec.querySelector('.ssec-h');
    if (h) { h.setAttribute('tabindex', '-1'); h.focus({ preventScroll: true }); }
  }
  function markNav(id) {
    pane.querySelectorAll('[data-snav]').forEach(function (a) {
      if (a.getAttribute('href') === '#' + id) a.setAttribute('aria-current', 'true'); else a.removeAttribute('aria-current');
    });
  }
  // The section in view is marked in the nav as the pane scrolls: an IntersectionObserver on the
  // sections (the band under the nav) and on the end of the pane (the last section, too short to
  // reach the band), no scroll listener.
  var spy = null, pinned = false;
  ['wheel', 'touchmove', 'keydown'].forEach(function (k) { pane.addEventListener(k, function () { pinned = false; }, { passive: true }); });
  function watchSections() {
    if (spy) { spy.disconnect(); spy = null; }
    pinned = false;
    var bar = pane.querySelector('.snav');
    if (!bar || !('IntersectionObserver' in window)) return;
    var secs = Array.prototype.slice.call(pane.querySelectorAll('.setup .ssec'));
    var end = pane.querySelector('[data-snav-end]');
    var seen = {}, atEnd = false;
    spy = new IntersectionObserver(function (entries) {
      entries.forEach(function (en) {
        if (en.target === end) atEnd = en.isIntersecting; else seen[en.target.id] = en.isIntersecting;
      });
      var current = atEnd && secs.length ? secs[secs.length - 1].id : null;
      for (var i = 0; !current && i < secs.length; i++) { if (seen[secs[i].id]) current = secs[i].id; }
      if (current && !pinned) markNav(current);
    }, { root: pane, rootMargin: '-' + (bar.offsetHeight + 4) + 'px 0px -55% 0px', threshold: 0 });
    secs.forEach(function (sec) { spy.observe(sec); });
    if (end) spy.observe(end);
  }
  // A focus or a jump must never scroll the sheet itself: its overflow is clipped (sj.css), and where
  // a browser can't clip, it is put back.
  sheet.addEventListener('scroll', function () { if (sheet.scrollTop !== 0) sheet.scrollTop = 0; });
  // After a save the pane comes back with the group's summary and its "Saved." line: focus goes to its Edit.
  document.addEventListener('htmx:afterSettle', function (e) {
    if (!e.detail || e.detail.target !== pane) return;
    if (jumpAfter) { jumpNow(); return; }
    var open = pane.querySelector('[data-sgc].editing');
    if (open) { var f = open.querySelector('[aria-invalid="true"]') || cardForm(open); if (f && f.focus && f !== cardForm(open)) f.focus(); return; }
    var ok = pane.querySelector('[data-sgc] .msg.ok');
    var ed = ok ? ok.closest('[data-sgc]').querySelector('[data-sgc-edit]') : null;
    if (ed && (!document.activeElement || document.activeElement === document.body || !pane.contains(document.activeElement))) ed.focus({ preventScroll: true });
  });

  // ---- Setup controls (re-wired after every swap) ----

  function wireTags(field) {
    if (field.__sjTags) return;
    field.__sjTags = true;
    var src = field.querySelector('.tags-src');
    var box = field.querySelector('.tags-box');
    var input = field.querySelector('.tags-input');
    if (!src || !box || !input) return;
    var values = src.value.split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
    src.hidden = true;
    box.hidden = false;

    function sync() { src.value = values.join('\n'); }
    function render() {
      box.querySelectorAll('.chip').forEach(function (c) { c.remove(); });
      values.forEach(function (v, i) {
        var chip = document.createElement('span'); chip.className = 'chip'; chip.title = v;
        var t = document.createElement('span'); t.className = 'chip-t'; t.dir = 'auto'; t.textContent = v;
        var x = document.createElement('button'); x.type = 'button'; x.className = 'chip-x';
        x.setAttribute('aria-label', 'Remove ' + v); x.textContent = '×';
        x.addEventListener('click', function () { values.splice(i, 1); render(); sync(); input.focus(); });
        chip.appendChild(t); chip.appendChild(x);
        box.insertBefore(chip, input);
      });
    }
    function commit() {
      if (input.value.trim() === '') { input.value = ''; return; }
      input.value.split('\n').forEach(function (v) { v = v.trim(); if (v && values.indexOf(v) === -1) values.push(v); });
      input.value = ''; render(); sync();
    }
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); commit(); }
      else if (e.key === 'Backspace' && input.value === '' && values.length) { values.pop(); render(); sync(); }
    });
    input.addEventListener('blur', commit);
    input.addEventListener('paste', function () { setTimeout(commit, 0); });
    var form = field.closest('form');
    if (form) form.addEventListener('submit', commit, true);   // a half-typed value still saves
    box.addEventListener('click', function (e) { if (e.target === box) input.focus(); });
    render();
  }

  function reindex(cols) {
    cols.querySelectorAll('[data-col]').forEach(function (col, i) {
      col.querySelectorAll('[name]').forEach(function (el) { el.name = el.name.replace(/schema\[\d+\]/, 'schema[' + i + ']'); });
      var lg = col.querySelector('legend'); if (lg) lg.textContent = 'Column ' + (i + 1);
    });
  }

  var previewTimer = null;
  function preview(form) {
    var out = document.getElementById('dedup-preview');
    var url = form.getAttribute('data-dedup-url');
    if (!out || !url) return;
    var names = [];
    form.querySelectorAll('[data-col]').forEach(function (col) {
      var u = col.querySelector('.uniq'), n = col.querySelector('input[name$="[name]"]');
      if (u && u.checked && n && n.value.trim()) names.push(n.value.trim());
    });
    var qs = names.map(function (n) { return 'unique[]=' + encodeURIComponent(n); }).join('&');
    clearTimeout(previewTimer);
    previewTimer = setTimeout(function () {
      fetch(url + (qs ? '?' + qs : ''), { headers: { 'HX-Request': 'true' } })
        .then(function (r) { return r.ok ? r.text() : ''; })
        .then(function (text) {
          if (!text) return;
          var tmp = document.createElement('textarea'); tmp.innerHTML = text;   // decode entities, no markup
          out.textContent = tmp.value;
        })
        .catch(function () {});
    }, 150);
  }

  function setArg(select) {
    var col = select.closest('[data-col]'); if (!col) return;
    var wrap = col.querySelector('[data-val-arg]'); if (!wrap) return;
    var arg = wrap.querySelector('input');
    var k = select.value;
    var hints = { phone: 'Country code, e.g. DE', geo: 'City, e.g. Berlin' };
    wrap.hidden = !(k === 'phone' || k === 'geo');
    if (arg) {
      arg.placeholder = hints[k] || '';
      if (k === 'phone') arg.setAttribute('list', 'setup-iso2'); else arg.removeAttribute('list');
    }
  }

  function reveal(el) {
    var id;
    if ((id = el.getAttribute('data-reveal-toggle'))) { var a = document.getElementById(id); if (a) a.hidden = !el.checked; }
    if ((id = el.getAttribute('data-reveal-on')) && el.checked) { var b = document.getElementById(id); if (b) b.hidden = false; }
    if ((id = el.getAttribute('data-reveal-off')) && el.checked) { var c = document.getElementById(id); if (c) c.hidden = true; }
  }

  pane.addEventListener('change', function (e) {
    var t = e.target;
    if (t.matches('[data-val-kind]')) setArg(t);
    if (t.matches('[data-reveal-toggle], [data-reveal-on], [data-reveal-off]')) reveal(t);
    var cols = t.closest('#setup-columns');
    if (cols && (t.classList.contains('uniq') || /\[name\]$/.test(t.name || ''))) preview(cols);
  });

  pane.addEventListener('click', function (e) {
    var t = e.target;
    var form = t.closest && t.closest('#setup-columns');
    if (!form) return;
    var cols = form.querySelector('[data-cols]');
    var rm = t.closest('[data-col-remove]');
    if (rm) {
      if (cols.querySelectorAll('[data-col]').length <= 1) return;   // keep at least one column
      rm.closest('[data-col]').remove();
      reindex(cols);
      preview(form);
    }
  });

  // ---- The Log (_details_log.tpl.php): Activity's Full log (activity-log.js loads it) ----
  // Oldest first, its newest line at the bottom. A long line folds to its start until Show more. Copy log and each
  // line's copy button put the lines as shown (their keys already hidden by the server) on the clipboard; Copy log asks
  // the server for every line of that run. "Show earlier lines" brings the lines before the first one shown.
  var CAP = 1000, FOLD = 160;
  function scrollerOf(node) { return (node && node.closest('#cc-feed')) || pane; }
  function runOf(node) { var s = node && node.closest('.logtab'); return s ? s.getAttribute('data-run') || '' : ''; }
  function logUrl(node, q) { var r = runOf(node); return base + 'log?' + q + (r ? '&run=' + encodeURIComponent(r) : ''); }
  function copyText(text, btn) {
    function said(ok) {
      if (window.sjToast) window.sjToast(ok ? 'Copied.' : "Couldn't copy. Select the lines and copy them.", ok ? 'success' : 'error');
    }
    function fallback() {
      var box = document.createElement('textarea');
      box.value = text; box.setAttribute('readonly', ''); box.style.position = 'fixed'; box.style.top = '0'; box.style.opacity = '0';
      document.body.appendChild(box); box.select();
      var ok = false;
      try { ok = document.execCommand && document.execCommand('copy'); } catch (err) { ok = false; }
      box.remove();
      if (btn && btn.isConnected) btn.focus({ preventScroll: true });
      said(ok);
    }
    var cb = navigator.clipboard;
    if (cb && cb.writeText) cb.writeText(text).then(function () { said(true); }, fallback); else fallback();
  }
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t.closest || !t.closest('.logtab')) return;
    var box = t.closest('.logtab');
    var more = t.closest('[data-log-more]');
    if (more) {
      var li = more.closest('li'), opened = !li.classList.contains('open');
      li.classList.toggle('open', opened);
      more.setAttribute('aria-expanded', String(opened));
      more.textContent = opened ? 'Show less' : 'Show more';
      return;
    }
    var one = t.closest('[data-log-copy-line]');
    if (one) { copyText(one.closest('li').getAttribute('data-copy') || '', one); return; }
    var all = t.closest('[data-log-copy]');
    if (all) {
      var onPage = function () { return Array.prototype.map.call(box.querySelectorAll('[data-log] > li:not(.learlier)'), function (li) { return li.getAttribute('data-copy') || ''; }).join('\n'); };
      // The page's own clock (minutes east of UTC): the copied times are the ones the Log shows (LocalTime).
      fetch(logUrl(box, 'copy=1&tz=' + String(-new Date().getTimezoneOffset())), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error(String(r.status))); })
        .then(function (text) { copyText(text, all); }, function () { copyText(onPage(), all); });
      return;
    }
    var earlier = t.closest('[data-log-earlier]');
    if (earlier) { loadEarlier(earlier); return; }
    if (t.closest('[data-log-jump]')) { var sc = scrollerOf(box); sc.scrollTop = sc.scrollHeight; var j = box.querySelector('[data-log-jump]'); if (j) j.hidden = true; }
  });
  function el(tag, cls, text) { var x = document.createElement(tag); if (cls) x.className = cls; if (text != null) x.textContent = text; return x; }
  function hhmmss(ts) { var d = new Date(ts); return isNaN(d) ? '' : [d.getHours(), d.getMinutes(), d.getSeconds()].map(function (n) { return String(n).padStart(2, '0'); }).join(':'); }
  function logLines(log) { return log.querySelectorAll(':scope > li:not(.lsep):not(.learlier)'); }
  // A line from the live stream, added to its run's Log where it is open on the page, once; the feed follows it only
  // while the reader is at the bottom (else "Jump to newest"); at most 1,000 lines stay, the oldest behind "Show earlier".
  function appendLog(line) {
    if (!line) return;
    var key = String(line.key || ''), seq = String(line.seq);
    // Activity's Full log, when it is shown: every run's lines, or the one run it shows (activity-log.js).
    var root = document.getElementById('act-log');
    var tab = root && !root.hidden ? root.querySelector('.logtab') : null;
    var only = tab ? tab.getAttribute('data-run') || '' : '';
    var log = tab && (only === '' || only === key) ? tab.querySelector('[data-log]') : null;
    if (!log || root.querySelector('[data-log-earlier].is-busy')) return;
    if (log.querySelector(':scope > li[data-key="' + (window.CSS && CSS.escape ? CSS.escape(key) : key) + '"][data-seq="' + seq + '"]')) return;
    var sc = scrollerOf(root), atBottom = sc.scrollTop + sc.clientHeight >= sc.scrollHeight - 6;
    // The run's step that was going has its result (or another one started): its live line goes, no row of its own. A step
    // another run said it started is over too (that run is over: this one goes on): its line stays, its time stopped.
    log.querySelectorAll(':scope > li.step-now').forEach(function (l) { if (l.getAttribute('data-key') === key) l.remove(); else stepOver(l); });
    var msg = String(line.msg || ''), time = hhmmss(line.ts);
    var credits = line.credits > 0 ? 'credits=+' + String(Math.round(line.credits * 100) / 100) : (line.ai ? 'AI: ' + line.ai : '');
    var li = el('li', (line.err ? 'err ' : '') + (msg.length > FOLD ? 'long' : ''));
    if (!li.className.trim()) li.removeAttribute('class');
    li.setAttribute('data-key', key); li.setAttribute('data-seq', seq);
    if (/\.started$/.test(String(line.kind || '')) && line.ts) { li.classList.add('step-now'); li.setAttribute('data-since', String(line.ts)); }
    li.setAttribute('data-copy', (time + ' ' + (line.kind || '') + ' ' + msg + (credits ? ' ' + credits : '')).trim());
    var meta = el('span', 'lmeta'); meta.appendChild(el('i', null, time)); meta.appendChild(document.createTextNode(' ' + (line.kind || '')));
    li.appendChild(meta);
    var full = el('span', 'lmsg', msg); full.setAttribute('dir', 'auto');
    if (credits) { full.appendChild(document.createTextNode(' ')); full.appendChild(el('i', null, credits)); }
    if (msg.length > FOLD) {
      var short = el('span', 'lmsg lshort', msg.slice(0, FOLD - 20).replace(/\s+$/, '') + '…'); short.setAttribute('dir', 'auto');
      var wrap = el('span', 'lfull'); wrap.appendChild(full);
      var more = el('button', 'lmore', 'Show more'); more.type = 'button'; more.setAttribute('aria-expanded', 'false'); more.setAttribute('data-log-more', '');
      li.appendChild(short); li.appendChild(wrap); li.appendChild(more);
    } else {
      li.appendChild(full);
    }
    // Every run's lines: a run's first line here comes under its own heading, as the server writes it.
    var last = logLines(log); last = last.length ? last[last.length - 1] : null;
    if (only === '' && (!last || last.getAttribute('data-key') !== key) && line.run) {
      var sep = el('li', 'lsep'); sep.setAttribute('data-key', key); sep.setAttribute('data-run', String(line.run)); sep.setAttribute('data-copy', 'Run ' + line.run);
      sep.appendChild(el('span', null, 'Run ' + line.run)); log.appendChild(sep);
    }
    var cp = el('button', 'lcopy'); cp.type = 'button'; cp.setAttribute('data-log-copy-line', ''); cp.setAttribute('aria-label', 'Copy this line'); cp.title = 'Copy this line';
    var tpl = root.querySelector('[data-log] .lcopy'); if (tpl) cp.innerHTML = tpl.innerHTML;
    li.appendChild(cp);
    log.appendChild(li);
    if (window.sjSince) window.sjSince();
    log.hidden = false;
    var bar = root.querySelector('.log-bar'); if (bar) bar.hidden = false;
    var empty = root.querySelector('[data-log-empty]'); if (empty) empty.remove();
    var lines = logLines(log);
    if (lines.length > CAP) {
      for (var i = 0; i < lines.length - CAP; i++) lines[i].remove();
      Array.prototype.forEach.call(log.querySelectorAll(':scope > li.lsep'), function (s) { var n = s.nextElementSibling; if (!n || n.classList.contains('lsep')) s.remove(); });
      var firstLine = logLines(log)[0];
      var head = log.querySelector(':scope > li.learlier');
      if (!head) {
        head = el('li', 'learlier');
        var b = el('button', 'btn ghost sm', 'Show earlier lines'); b.type = 'button'; b.setAttribute('data-log-earlier', '');
        head.appendChild(b); log.insertBefore(head, log.firstChild);
      }
      if (firstLine) head.querySelector('[data-log-earlier]').setAttribute('data-before', firstLine.getAttribute('data-key') + ':' + firstLine.getAttribute('data-seq'));
    }
    var count = root.querySelector('[data-log-count]'), n = logLines(log).length;
    if (count) count.textContent = n.toLocaleString('en-US') + (n === 1 ? ' line' : ' lines') + ', newest at the bottom';
    var jump = root.querySelector('[data-log-jump]');
    if (atBottom) { sc.scrollTop = sc.scrollHeight; if (jump) jump.hidden = true; }
    else if (jump) jump.hidden = false;
  }
  function loadEarlier(btn) {
    var before = btn.getAttribute('data-before');
    if (!before || btn.classList.contains('is-busy')) return;
    btn.classList.add('is-busy'); btn.textContent = 'Loading…';
    var box = btn.closest('.logtab'), log = box.querySelector('[data-log]'), sc = scrollerOf(box), keep = sc.scrollHeight - sc.scrollTop;
    fetch(logUrl(box, 'before=' + encodeURIComponent(before)), { headers: { 'HX-Request': 'true' }, credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(new Error(String(r.status))); })
      .then(function (html) {
        var tpl = document.createElement('template'); tpl.innerHTML = '<ol>' + html + '</ol>';
        var items = Array.prototype.slice.call(tpl.content.firstChild.children);
        var head = btn.closest('li');
        var next = head.nextElementSibling;
        items.forEach(function (it) { log.insertBefore(it, head); });
        head.remove();
        if (next && next.classList.contains('lsep')) {
          var prev = next.previousElementSibling;
          if (prev && prev.getAttribute('data-key') === next.getAttribute('data-key')) next.remove();
        }
        sc.scrollTop = sc.scrollHeight - keep;   // the reader stays where they were
      }, function () { btn.classList.remove('is-busy'); btn.textContent = 'Show earlier lines'; });
  }
  document.addEventListener('sj:activity', function (e) { if (e.detail && e.detail.log) appendLog(e.detail.log); });
  // A step a run said it started and never said done is over once its run is (StepStarted): its line kept as it is, its time
  // stopped. The Log drawn again leaves it out.
  function stepOver(li) {
    li.classList.remove('step-now'); li.removeAttribute('data-since');
    li.querySelectorAll('.spin, .since').forEach(function (x) { x.remove(); });
  }
  // The search runs no more, or its next run started (the run on screen changed): every step still said going is over.
  var runOnScreen = null;
  document.addEventListener('sj:state', function () {
    var s = document.getElementById('wb-state'), run = document.getElementById('wb-run');
    var now = run ? run.textContent : '';
    var moved = runOnScreen !== null && now !== runOnScreen;
    runOnScreen = now;
    if (!s || (s.getAttribute('data-status') === 'running' && !moved)) return;
    document.querySelectorAll('#act-log li.step-now').forEach(stepOver);
  });
  document.addEventListener('sj:log', function (e) { appendLog(e.detail); });
  document.addEventListener('scroll', function (e) {
    var sc = e.target;
    if (!sc || !sc.querySelectorAll) return;
    sc.querySelectorAll('[data-log-jump]:not([hidden])').forEach(function (j) { if (sc.scrollTop + sc.clientHeight >= sc.scrollHeight - 6) j.hidden = true; });
  }, true);
  window.sjLogs = { append: appendLog, wire: function (root) { wire(root); } };

  function wire(root) {
    root.querySelectorAll('[data-tags]').forEach(wireTags);
    if (root === pane) watchSections();
    root.querySelectorAll('[data-log]').forEach(function (log) { log.setAttribute('data-fold', ''); });
  }
  document.body.addEventListener('htmx:afterSettle', function (e) {
    if (e.target === pane || pane.contains(e.target)) wire(pane);
    else if (e.target && e.target.closest && e.target.closest('[data-log-root]')) wire(e.target.closest('[data-log-root]'));
  });

  if (/^#details=/.test(location.hash)) fromHash();
})();
