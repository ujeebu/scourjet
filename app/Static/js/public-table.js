/* The public table (a share link's page: share/_table.tpl.php; an example's page: examples/show.tpl.php). A filter box (every
 * word typed, in any cell), sort by a column (numbers as numbers, empty cells last) from its header or from a menu
 * (data-pt-order: '' as collected, else the column), the first data-page rows (data-page-narrow on a phone, 720 px and
 * under) and "Show more" for as many again. On a page in French or Spanish, the count line's words come from the page
 * (data-pt-words: its language and three ICU messages, plural and {name} only, read by say() with the browser's
 * Intl.PluralRules); an English page keeps the words below, unless it gives its own (an example's: html, its figures in
 * bold, the page's own markup with only numbers put in).
 * It only reorders and hides the rows the page already has: it never calls the server, sets no cookie and reads nothing
 * but the table, so the page holds nothing a script could take. Without it, every row shows (public.lyt.php's noscript).
 */
(function () {
  'use strict';

  var collator = window.Intl && Intl.Collator ? new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' }) : null;
  var lang = 'en';
  function fmt(n) { return Number(n).toLocaleString(lang); }
  // The matching closing brace of the "{" at i, or -1.
  function closing(s, i) {
    for (var d = 0; i < s.length; i++) { if (s[i] === '{') d++; else if (s[i] === '}' && --d === 0) return i; }
    return -1;
  }
  // The branches of a plural's rest ("one {# row} other {# rows}"), by selector.
  function branches(rest) {
    var out = {}, i = 0;
    while (i < rest.length) {
      var open = rest.indexOf('{', i);
      if (open < 0) break;
      var key = rest.slice(i, open).trim(), end = closing(rest, open);
      if (end < 0) break;
      out[key] = rest.slice(open + 1, end);
      i = end + 1;
    }
    return out;
  }
  // An ICU message with {name} values and {name, plural, =N {..} one {..} other {..}} choices; # is the plural's number.
  function say(msg, args, hash) {
    var out = '', i = 0;
    while (i < msg.length) {
      var c = msg.charAt(i);
      if (c === '{') {
        var end = closing(msg, i);
        if (end < 0) return out + msg.slice(i);
        var inner = msg.slice(i + 1, end), parts = inner.split(','), name = parts[0].trim();
        if (parts.length > 2 && parts[1].trim() === 'plural') {
          var n = Number(args[name]), b = branches(parts.slice(2).join(','));
          var cat = window.Intl && Intl.PluralRules ? new Intl.PluralRules(lang).select(n) : (n === 1 ? 'one' : 'other');
          var text = b['=' + n] !== undefined ? b['=' + n] : (b[cat] !== undefined ? b[cat] : (b.other || ''));
          out += say(text, args, n);
        } else {
          out += args[name] === undefined ? '{' + inner + '}' : (typeof args[name] === 'number' ? fmt(args[name]) : String(args[name]));
        }
        i = end + 1;
      } else if (c === '#' && hash !== undefined) { out += fmt(hash); i++; }
      else { out += c; i++; }
    }
    return out;
  }
  function text(cell) { return cell ? (cell.textContent || '').trim() : ''; }
  // A cell read as a number: an amount with its currency sign or unit, a count with its thousands separators. A value with
  // more figures after the number (a date, a range) is not one: the collator compares those part by part.
  var SPACES = new RegExp('[\\s,\\u00a0\\u202f]', 'g');
  function num(s) {
    var t = s.replace(SPACES, '');
    var m =/^[^\d-]{0,4}(-?\d+(?:\.\d+)?)[^\d]{0,8}$/.exec(t);
    return m ? parseFloat(m[1]) : NaN;
  }
  // A cell read as a day: a date with its year, written as pages write them ("2027-03-01", "1 March 2027").
  function day(s) { return /(^|\D)\d{4}(\D|$)/.test(s) ? Date.parse(s) : NaN; }
  function compare(a, b) {
    var x = num(a), y = num(b);
    if (!isNaN(x) && !isNaN(y)) return x - y;
    x = day(a); y = day(b);
    if (!isNaN(x) && !isNaN(y)) return x - y;
    return collator ? collator.compare(a, b) : (a < b ? -1 : a > b ? 1 : 0);
  }

  function init(root) {
    var body = root.querySelector('tbody');
    if (!body) return;
    var rows = Array.prototype.slice.call(body.rows);
    var narrow = parseInt(root.getAttribute('data-page-narrow'), 10);
    var page = (narrow && window.matchMedia && window.matchMedia('(max-width: 720px)').matches ? narrow : 0) || parseInt(root.getAttribute('data-page'), 10) || 50;
    var shown = page;
    var order = rows.slice();
    var words = rows.map(function (r) { return (r.textContent || '').toLocaleLowerCase(); });
    rows.forEach(function (r, i) { r.__pt = i; });
    var filter = root.querySelector('[data-pt-filter]');
    var more = root.querySelector('[data-pt-more]');
    var count = root.querySelector('[data-pt-count]');
    var heads = Array.prototype.slice.call(root.querySelectorAll('thead th'));
    var menu = root.querySelector('[data-pt-order]');
    var sortCol = -1, sortDir = 1, timer = null;
    var said = null;
    try { said = JSON.parse(root.getAttribute('data-pt-words') || 'null'); } catch (e) { said = null; }
    if (said && said.lang) lang = said.lang;

    function query() { return filter ? filter.value.trim().toLocaleLowerCase() : ''; }
    function matching() {
      var q = query();
      if (q === '') return order;
      var parts = q.split(/\s+/);
      return order.filter(function (r) {
        var w = words[r.__pt];
        for (var i = 0; i < parts.length; i++) { if (w.indexOf(parts[i]) === -1) return false; }
        return true;
      });
    }
    function render() {
      var m = matching(), on = {}, i;
      for (i = 0; i < m.length && i < shown; i++) { on[m[i].__pt] = true; }
      var frag = document.createDocumentFragment();
      order.forEach(function (r) { r.hidden = !on[r.__pt]; frag.appendChild(r); });
      body.appendChild(frag);
      var visible = Math.min(m.length, shown), total = rows.length;
      if (more) more.hidden = m.length <= shown;
      if (count && said) {
        var line = query() !== '' ? say(said.match, { matched: m.length, total: total })
          : visible < total ? say(said.showing, { shown: visible, total: total }) : say(said.rows, { count: total });
        if (said.html) count.innerHTML = line; else count.textContent = line;
      } else if (count) {
        count.textContent = query() !== '' ? fmt(m.length) + ' of ' + fmt(total) + (total === 1 ? ' row matches' : ' rows match')
          : visible < total ? 'Showing ' + fmt(visible) + ' of ' + fmt(total) + ' rows' : fmt(total) + (total === 1 ? ' row' : ' rows');
      }
    }
    function sortBy(col, dir) {
      if (col < 0) {   // as collected
        sortCol = -1; sortDir = 1;
        order = rows.slice();
        heads.forEach(function (th) { th.setAttribute('aria-sort', 'none'); });
        if (menu) menu.value = '';
        render();
        return;
      }
      sortDir = dir || (col === sortCol ? -sortDir : 1);
      sortCol = col;
      if (menu) menu.value = String(col);
      var keyed = rows.map(function (r) { return { r: r, v: text(r.cells[col]) }; });
      keyed.sort(function (a, b) {
        if (a.v === '' || b.v === '') return a.v === b.v ? a.r.__pt - b.r.__pt : (a.v === '' ? 1 : -1);   // empty cells last, either way
        return (compare(a.v, b.v) * sortDir) || (a.r.__pt - b.r.__pt);
      });
      order = keyed.map(function (k) { return k.r; });
      heads.forEach(function (th, i) { th.setAttribute('aria-sort', i === col ? (sortDir === 1 ? 'ascending' : 'descending') : 'none'); });
      render();
    }

    root.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('[data-pt-sort]');
      if (b) { sortBy(parseInt(b.getAttribute('data-pt-sort'), 10)); return; }
      if (e.target.closest && e.target.closest('[data-pt-more]')) {
        var before = Math.min(matching().length, shown);
        shown += page;
        render();
        // The first row that just showed takes the focus when the button left; else the button keeps it.
        if (more && more.hidden) {
          var first = matching()[before];
          var link = first && first.querySelector('a, span');
          var box = root.querySelector('.pt-box');
          if (link && link.tagName === 'A') link.focus(); else if (box) box.focus();
        }
      }
    });
    if (menu) {
      menu.addEventListener('change', function () { sortBy(menu.value === '' ? -1 : parseInt(menu.value, 10), 1); });
    }
    if (filter) {
      filter.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { shown = page; render(); }, 120);
      });
    }
    render();
  }

  function start() { Array.prototype.forEach.call(document.querySelectorAll('[data-pt]'), init); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
