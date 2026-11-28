// Adding a column, and showing a hidden one, from the command center (spec item 21): the Columns pane's "Add a column" and
// "Hidden columns" (_column_menu.tpl.php, mode 'add'), and "/add Name" from the prompt (cc.js dispatches sj:add-column).
// Each posts to /datasets/{id}/schema, whose answer is the table's header rows again (#wb-head), with the fill prompt and the
// toast. The forms are plain, so a page with no table (nothing found yet) posts and comes back; while the page has a header
// they are htmx forms swapping it, as the header's own menus are, so "Apply this change" (sj.js) can send one again with the
// person's choice. /add posts a form of this module's own the same way. Once the header settles with the Columns pane open,
// the pane loads again, with the new column in it (on the page that comes back, when the header's columns changed). One job,
// no globals: an ES module listening on the document.
const view = document.getElementById('workbook');
const url = view ? '/datasets/' + encodeURIComponent(view.getAttribute('data-dataset') || '') + '/schema' : '';
let own = null;   // the form /add posts

function enhance(form) {
  if (!document.getElementById('wb-head') || !window.htmx || form.hasAttribute('hx-post')) return;
  form.setAttribute('hx-post', form.getAttribute('action') || url);
  form.setAttribute('hx-target', '#wb-head');
  form.setAttribute('hx-swap', 'innerHTML');
  window.htmx.process(form);
}

function enhancePane() {
  document.querySelectorAll('#details-pane form[data-col-pane]').forEach(enhance);
}

function field(form, name, value) {
  const i = document.createElement('input');
  i.type = 'hidden';
  i.name = name;
  i.value = value;
  form.appendChild(i);
  return i;
}

function ownForm() {
  if (own && own.isConnected) return own;
  own = document.createElement('form');
  own.method = 'post';
  own.action = url;
  own.hidden = true;
  own.setAttribute('data-col-add-own', '');
  field(own, 'column_menu', 'add');
  field(own, 'name', '');
  field(own, 'type', 'string');
  document.body.appendChild(own);
  return own;
}

document.addEventListener('sj:add-column', (e) => {
  const name = String((e.detail && e.detail.name) || '').trim().slice(0, 60);
  if (!name || !url) return;
  const form = ownForm();
  form.elements.namedItem('name').value = name;
  enhance(form);
  if (form.hasAttribute('hx-post')) {
    window.htmx.ajax('POST', url, { source: form, target: '#wb-head', swap: 'innerHTML' });
  } else {
    form.requestSubmit();   // no table on the page: the plain post, and the page comes back with the column
  }
});

function columnsOpen() {
  return !!window.sjDetails && window.sjDetails.isOpen() && window.sjDetails.current() === 'columns';
}

// A new or shown column changes the header's signature, and the page renders again (workbook.js): the address keeps the
// pane, so it opens again on the page that comes back (details.js reads #details=columns).
document.addEventListener('htmx:afterSwap', (e) => {
  const target = e.detail && e.detail.target;
  if (!target || target.id !== 'wb-head' || !columnsOpen() || location.hash === '#details=columns') return;
  history.replaceState(null, '', location.pathname + location.search + '#details=columns');
});

document.addEventListener('htmx:afterSettle', (e) => {
  const target = e.detail && e.detail.target;
  if (!target) return;
  if (target.id === 'details-pane') { enhancePane(); return; }
  if (target.id === 'wb-head' && columnsOpen()) window.sjDetails.open('columns');
});

enhancePane();
