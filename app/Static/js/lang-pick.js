/* The language control in a public page's header (Elements/lang_pick.elm.php). It is a native <details>, so it opens and
 * closes without this script, with a click, Enter or Space. This adds what a menu does: Escape closes it and puts focus
 * back on its button, and a click or focus beside it closes it. It never calls the server. */
(function () {
  'use strict';
  function open() { return Array.prototype.slice.call(document.querySelectorAll('details[data-lang-pick][open]')); }
  function close(d, focus) {
    d.open = false;
    var s = focus && d.querySelector('summary');
    if (s) s.focus();
  }
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    open().forEach(function (d) {
      e.preventDefault();
      close(d, d.contains(document.activeElement) || document.activeElement === document.body);
    });
  });
  document.addEventListener('click', function (e) {
    open().forEach(function (d) { if (!d.contains(e.target)) close(d, false); });
  });
  document.addEventListener('focusin', function (e) {
    open().forEach(function (d) { if (!d.contains(e.target)) close(d, false); });
  });
})();
