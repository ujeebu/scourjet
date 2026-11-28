/* Ctrl/Cmd+K palette: jump to a search, or start a new one. On a search's page it also shows or folds the command
 * center (on a phone: shows it or the table), puts the focus in its prompt, and opens the newest run's Log (spec 6.4).
 *
 * window.sjPalette = { open(), close(), filter(text) }
 * Data: GET /searches/palette.json -> [{id, name, state, rows}]. Built with textContent only,
 * so search names are never interpreted as HTML.
 */
(function () {
  'use strict';

  var PILL = { 'Planning': 'plan', 'Running': 'run', 'Needs you': 'need', 'Done': 'done', 'Paused': 'paused', 'Stopped': 'stopped' };
  var wrap = null, input = null, list = null, items = [], shown = [], active = -1, lastFocus = null, loaded = false;

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  }

  function build() {
    wrap = el('div', 'pal-wrap');
    wrap.hidden = true;
    var box = el('div', 'pal');
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-label', 'Searches');
    input = el('input');
    input.type = 'text';
    input.placeholder = 'Find a search, or start a new one';
    input.setAttribute('aria-label', 'Find a search');
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-expanded', 'true');
    input.setAttribute('aria-controls', 'sjPaletteList');
    input.autocomplete = 'off';
    list = el('div', 'rlist');
    list.id = 'sjPaletteList';
    list.setAttribute('role', 'listbox');
    box.appendChild(input);
    box.appendChild(list);
    wrap.appendChild(box);
    document.body.appendChild(wrap);

    wrap.addEventListener('mousedown', function (e) { if (e.target === wrap) close(); });
    list.addEventListener('click', function (e) {
      var a = e.target.closest && e.target.closest('[data-act]');
      if (a) { e.preventDefault(); act(a.getAttribute('data-act')); }
    });
    input.addEventListener('input', function () { render(input.value); });
    input.addEventListener('keydown', onKey);
  }

  function row(href, name, sub, count) {
    var a = el('a');
    a.href = href;
    a.setAttribute('role', 'option');
    a.setAttribute('aria-selected', 'false');
    var t = el('span', 't');
    t.appendChild(el('b', null, name));
    var small = el('small');
    if (sub && sub.state) small.appendChild(el('span', 'st ' + (PILL[sub.state] || ''), sub.state));
    else if (sub) small.textContent = sub.text;
    t.appendChild(small);
    a.appendChild(t);
    if (count != null) a.appendChild(el('span', 'count-badge n', Number(count).toLocaleString()));
    return a;
  }

  // The page's own actions (a search's page: its command center).
  function actions() {
    var c = window.sjCc;
    if (!c) return [];
    var list = [{ act: 'cc', name: c.toggleName(), sub: c.phone() ? 'the command center or the rows' : 'the frame on the left', keys: 'command center panel table' },
                { act: 'ask', name: 'Ask or steer', sub: 'the command center\'s prompt', keys: 'prompt message' }];
    if (c.hasLog()) list.push({ act: 'log', name: 'Open the newest run\'s Log', sub: 'the engine\'s lines for that run', keys: 'log' });
    return list;
  }
  function act(name) {
    var c = window.sjCc;
    close();
    if (!c) return;
    if (name === 'cc') c.toggle();
    else if (name === 'ask') c.focus();
    else if (name === 'log') c.openLog();
  }

  function render(q) {
    q = (q || '').trim().toLowerCase();
    list.textContent = '';
    shown = [];
    actions().forEach(function (x) {
      if (q && (x.name + ' ' + x.keys).toLowerCase().indexOf(q) === -1) return;
      var a = row('#', x.name, { text: x.sub }, null);
      a.setAttribute('data-act', x.act);
      list.appendChild(a); shown.push(a);
    });
    items.forEach(function (s) {
      if (q && String(s.name).toLowerCase().indexOf(q) === -1) return;
      var a = row('/datasets/' + encodeURIComponent(s.id), s.name, { state: s.state }, s.rows);
      list.appendChild(a); shown.push(a);
    });
    var fresh = row('/', 'New search', { text: 'start from a prompt' }, null);
    list.appendChild(fresh); shown.push(fresh);
    setActive(q && shown.length > 1 ? 0 : -1);
    if (window.sjAnnounce) window.sjAnnounce(list.querySelectorAll('a:not([data-act])').length - 1 + ' searches');
  }

  function setActive(i) {
    active = i;
    shown.forEach(function (a, k) {
      a.setAttribute('aria-selected', k === i ? 'true' : 'false');
      if (k === i) { a.id = 'sjPaletteActive'; input.setAttribute('aria-activedescendant', a.id); a.scrollIntoView({ block: 'nearest' }); }
      else if (a.id === 'sjPaletteActive') a.removeAttribute('id');
    });
    if (i < 0) input.removeAttribute('aria-activedescendant');
  }

  function onKey(e) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (!shown.length) return;
      var n = e.key === 'ArrowDown' ? active + 1 : active - 1;
      setActive((n + shown.length) % shown.length);
    } else if (e.key === 'Enter') {
      var target = shown[active >= 0 ? active : 0];
      if (target && target.hasAttribute('data-act')) { e.preventDefault(); act(target.getAttribute('data-act')); }
      else if (target) { e.preventDefault(); window.location.href = target.getAttribute('href'); }
    } else if (e.key === 'Escape') {
      e.preventDefault(); e.stopPropagation(); close();
    } else if (e.key === 'Tab') {
      e.preventDefault();   // the input is the only stop; arrows move through the list
    }
  }

  function load() {
    fetch('/searches/palette.json', { headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : []; })
      .then(function (d) { items = Array.isArray(d) ? d : []; loaded = true; render(input.value); })
      .catch(function () { items = []; render(input.value); });
  }

  function open() {
    if (!wrap) build();
    lastFocus = document.activeElement;
    wrap.hidden = false;
    input.value = '';
    render('');
    load();
    input.focus();
  }

  function close() {
    if (!wrap || wrap.hidden) return;
    wrap.hidden = true;
    if (lastFocus && lastFocus.focus) lastFocus.focus();
  }

  window.sjPalette = {
    open: open,
    close: close,
    filter: function (text) { if (!wrap) build(); input.value = text || ''; render(text); }
  };
})();
