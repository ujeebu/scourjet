// Self-hosted setup: the link the installer prints carries the setup code in its fragment (/setup#t=...), which never
// reaches a server log or a Referer. This reads it once, clears it from the address bar, puts it in the form's field and
// sends the form (the server consumes the code and opens the setup session). Without JavaScript, the field takes the code.
(function () {
  'use strict';
  var form = document.getElementById('setup-token-form');
  if (!form) return;
  var m = /(?:^|[#&])t=(sjs_[A-Za-z0-9_-]+)/.exec(location.hash || '');
  if (!m) return;
  try { history.replaceState(null, '', location.pathname + location.search); } catch (e) { location.hash = ''; }
  var field = form.querySelector('input[name="token"]');
  if (!field) return;
  field.value = m[1];
  var go = form.querySelector('button[type="submit"]');
  if (form.requestSubmit) { form.requestSubmit(go || undefined); } else { form.submit(); }
})();
