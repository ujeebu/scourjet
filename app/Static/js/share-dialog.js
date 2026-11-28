// The workbook's Share dialog (share/_dialog.tpl.php, ShareController). The Share button loads the dialog's body into
// #share-dlg (htmx; sj.js shows the button working and takes no second click meanwhile); once it is in, the dialog opens
// and takes the focus, kept inside it while open (Tab), given back to the Share button when it closes (✕, Escape, a click
// beside it). Create link, Update and Revoke answer with the body again (their buttons busy until then, sj.js); a refusal
// (422) or the day's limit (429) is shown there too, not as a failure toast. Copy puts a link on the clipboard, or selects
// it to copy by hand when the browser refuses. "Show all" shows the links past the first ones.
const wrap = document.getElementById('share-wrap');
const dlg = document.getElementById('share-dlg');
const opener = document.getElementById('wb-share');

if (wrap && dlg) {
  let back = null;
  const confirmOpen = () => { const c = document.getElementById('sj-confirm'); return !!(c && !c.hidden); };
  const focusables = () => Array.from(dlg.querySelectorAll('a[href], button:not([hidden]), input, [tabindex]:not([tabindex="-1"])'))
    .filter((el) => !el.closest('[hidden]') && el.offsetParent !== null);
  const toast = (msg, type) => { if (window.sjToast) window.sjToast(msg, type || 'success'); };

  // Where the focus goes once the body is in: a link just made, its Copy; else Create link; else the close button.
  const focusIn = () => {
    const to = dlg.querySelector('.shd-link [data-share-copy]') || dlg.querySelector('.shd-create button') || dlg.querySelector('[data-share-close]');
    if (to) to.focus();
  };
  const open = () => {
    back = document.activeElement && document.activeElement !== document.body ? document.activeElement : opener;
    wrap.hidden = false;
    document.documentElement.classList.add('share-open');
    focusIn();
  };
  const close = () => {
    wrap.hidden = true;
    document.documentElement.classList.remove('share-open');
    dlg.innerHTML = '';
    const to = back && back.isConnected ? back : opener;
    back = null;
    if (to && to.focus) to.focus();
  };

  document.addEventListener('htmx:beforeSwap', (e) => {
    const d = e.detail || {};
    if (d.target === dlg && d.xhr && (d.xhr.status === 422 || d.xhr.status === 429)) { d.shouldSwap = true; d.isError = false; }
  });
  document.addEventListener('htmx:afterSwap', (e) => {
    if (!e.detail || e.detail.target !== dlg) return;
    if (wrap.hidden) open(); else focusIn();
  });

  wrap.addEventListener('mousedown', (e) => { if (e.target === wrap) close(); });
  dlg.addEventListener('click', (e) => {
    if (e.target.closest('[data-share-close]')) { close(); return; }
    const c = e.target.closest('[data-share-copy]');
    if (c) { copy(c.getAttribute('data-share-copy') || ''); return; }
    const more = e.target.closest('[data-share-more]');
    if (more) {
      const rows = Array.from(dlg.querySelectorAll('[data-share-more-row]'));
      rows.forEach((r) => { r.hidden = false; });
      more.hidden = true;
      const first = rows[0] && rows[0].querySelector('button');
      if (first) first.focus();
    }
  });
  document.addEventListener('keydown', (e) => {
    if (wrap.hidden || confirmOpen()) return;
    if (e.key === 'Escape') { e.preventDefault(); close(); return; }
    if (e.key !== 'Tab') return;
    const f = focusables();
    if (f.length === 0) return;
    const first = f[0], last = f[f.length - 1];
    if (e.shiftKey && (document.activeElement === first || !dlg.contains(document.activeElement))) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && (document.activeElement === last || !dlg.contains(document.activeElement))) { e.preventDefault(); first.focus(); }
  });

  const copy = async (url) => {
    if (url === '') return;
    try {
      await navigator.clipboard.writeText(url);
      toast('Link copied.');
    } catch (err) {
      // No clipboard here (an http page, a refusal): the link selected in its box, to copy by hand.
      const box = dlg.querySelector('[data-share-url]');
      if (box && box.value === url) { box.focus(); box.select(); }
      toast('Press Ctrl+C to copy the link: ' + url, 'info');
    }
  };
}
