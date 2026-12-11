/* ScourJet shared UI helpers.
 *
 * Menu contract:
 *   <button data-menu data-menu-target="#id" aria-haspopup="true" aria-expanded="false">
 *   <div class="menu" id="id" hidden>...</div>
 *   Optional on the trigger: data-menu-post="/url" POSTs once on first open and then
 *   removes the trigger's [data-menu-badge] (used by the notifications bell).
 *   window.sjMenuClose(trigger) closes the menu open from that trigger, if it is.
 *
 * window.sjAnnounce(text)  polite announcement through the layout's #sj-live region: search
 *                          state changes and the palette's result count, never row arrivals.
 * window.sjPalette         set by palette.js; Ctrl/Cmd+K calls sjPalette.open().
 * window.sjConfirm(message, onConfirm, {danger, title, okLabel}); [data-confirm] on a form or
 *                          link asks first (data-confirm-title, data-confirm-ok).
 * window.sjToast(message, type); an HTMX `HX-Trigger: {"sj:toast": {...}}` header shows one.
 * window.sjMsg(el, level, text) one message component, levels error | warning | info | success.
 * window.sjBusy             busy states for every control that calls the server (see below).
 * Notifications            the bell polls GET /notifications; new ones toast into #sj-ntoasts;
 *                          seen when the panel opens, read when one is opened (see below).
 * .sj-combo                the settings model combobox (Elements/combobox.elm.php).
 */
(function () {
  'use strict';

  // ---- fields a browser fills only when asked ----
  // [data-fill-on-tap] (the password tab's fields) comes read-only, so a password manager fills nothing as the page loads;
  // a tap or the focus makes it writable before anything is typed, and the manager's own list still offers the sign-in.
  function fillOnTap(e) {
    var t = e.target;
    if (t && t.matches && t.matches('input[data-fill-on-tap][readonly]')) t.removeAttribute('readonly');
  }
  document.addEventListener('pointerdown', fillOnTap, true);
  document.addEventListener('focusin', fillOnTap, true);

  // ---- aria-live announcer ----
  var live = null;
  function liveRegion() {
    if (live && live.isConnected) return live;
    live = document.getElementById('sj-live');
    if (live) return live;
    live = document.createElement('div');
    live.className = 'sr-only';
    live.setAttribute('role', 'status');
    live.setAttribute('aria-live', 'polite');
    live.setAttribute('aria-atomic', 'true');
    document.body.appendChild(live);
    return live;
  }
  window.sjAnnounce = function (text) {
    var el = liveRegion();
    el.textContent = '';
    // Clear first, then set on the next tick, so repeated identical text is re-read.
    setTimeout(function () { el.textContent = String(text == null ? '' : text); }, 30);
  };

  // ---- menus ----
  var openTrigger = null;

  function targetOf(trigger) {
    var sel = trigger.getAttribute('data-menu-target');
    return sel ? document.querySelector(sel) : null;
  }

  function closeMenu(returnFocus) {
    if (!openTrigger) return;
    var trigger = openTrigger, menu = targetOf(trigger);
    openTrigger = null;
    if (menu) menu.hidden = true;
    trigger.setAttribute('aria-expanded', 'false');
    if (returnFocus) trigger.focus();
  }

  function openMenu(trigger) {
    var menu = targetOf(trigger);
    if (!menu) return;
    closeMenu(false);
    menu.hidden = false;
    trigger.setAttribute('aria-expanded', 'true');
    openTrigger = trigger;
    var url = trigger.getAttribute('data-menu-post');
    var badge = trigger.querySelector('[data-menu-badge]');
    if (url && badge && !trigger.__sjPosted) {
      trigger.__sjPosted = true;
      fetch(url, { method: 'POST', headers: window.sjCsrfHeaders({ 'X-Requested-With': 'fetch' }) })
        .then(function () {
          badge.remove();
          trigger.setAttribute('aria-label', (trigger.getAttribute('aria-label') || '').replace(/,\s*\d+ unread$/, ''));
        }, function () { trigger.__sjPosted = false; });
    }
  }

  document.addEventListener('click', function (e) {
    var trigger = e.target.closest && e.target.closest('[data-menu]');
    if (trigger) {
      e.preventDefault();
      if (openTrigger === trigger) closeMenu(false); else openMenu(trigger);
      return;
    }
    if (openTrigger) {
      var menu = targetOf(openTrigger);
      if (!menu || !menu.contains(e.target)) closeMenu(false);
    }
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && openTrigger) {
      e.preventDefault();
      closeMenu(true);
      return;
    }
    // Ctrl/Cmd+K opens the palette when one is registered.
    if ((e.metaKey || e.ctrlKey) && !e.altKey && !e.shiftKey && (e.key === 'k' || e.key === 'K')) {
      if (window.sjPalette && typeof window.sjPalette.open === 'function') {
        e.preventDefault();
        closeMenu(false);
        window.sjPalette.open();
      }
    }
  });

  // window.sjMenuClose(trigger): closes the menu open from that trigger (sjHold: a menu whose button waits).
  window.sjMenuClose = function (trigger) { if (openTrigger && openTrigger === trigger) closeMenu(false); };

  // Tabbing out of an open menu closes it.
  document.addEventListener('focusin', function (e) {
    if (!openTrigger) return;
    var menu = targetOf(openTrigger);
    if (menu && !menu.contains(e.target) && e.target !== openTrigger) closeMenu(false);
  });
})();

// ---- confirm dialog ----
// ---- hosted edition: CSRF token on every write, prompt examples ----
// The hosted shell carries <meta name="csrf-token">. HostedGate refuses a POST, PUT, PATCH or
// DELETE without it: htmx requests get the X-CSRF-Token header, plain forms a _csrf field on
// submit, and window.sjCsrfHeaders() gives fetch() callers the header. Self-hosted has no meta
// tag, so nothing is added. [data-fill-target] buttons (onboarding examples) fill a textarea.
(function () {
  'use strict';
  function token() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') || '' : ''; }
  window.sjCsrfHeaders = function (h) { h = h || {}; var t = token(); if (t) h['X-CSRF-Token'] = t; return h; };
  document.addEventListener('htmx:configRequest', function (e) {
    var t = token();
    if (t && e.detail && e.detail.verb && e.detail.verb.toLowerCase() !== 'get') e.detail.headers['X-CSRF-Token'] = t;
  });
  document.addEventListener('submit', function (e) {
    var f = e.target, t = token();
    if (!t || !f || f.tagName !== 'FORM' || (f.getAttribute('method') || 'get').toLowerCase() === 'get') return;
    var i = f.querySelector('input[name="_csrf"]');
    if (!i) { i = document.createElement('input'); i.type = 'hidden'; i.name = '_csrf'; f.appendChild(i); }
    i.value = t;
  }, true);
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-fill-target]');
    if (!b) return;
    var ta = document.querySelector(b.getAttribute('data-fill-target'));
    if (!ta) return;
    ta.value = b.getAttribute('data-fill') || '';
    ta.dispatchEvent(new Event('input', { bubbles: true }));
    ta.focus();
  });
})();

(function () {
  'use strict';
  var overlay = document.getElementById('sj-confirm');
  if (!overlay) return;
  var titleEl = document.getElementById('sj-confirm-title');
  var msgEl   = document.getElementById('sj-confirm-msg');
  var okBtn   = document.getElementById('sj-confirm-ok');
  var cancel  = document.getElementById('sj-confirm-cancel');
  var pending = null, opener = null;
  function open(o) {
    opener = document.activeElement;
    titleEl.textContent = o.title || 'Are you sure?';
    msgEl.textContent   = o.message || '';
    okBtn.textContent   = o.okLabel || 'Confirm';
    cancel.textContent  = o.cancelLabel || 'Cancel';   // data-confirm-cancel, e.g. "Keep running"
    okBtn.classList.toggle('danger', !!o.danger);   // data-confirm-variant="danger": a red OK button
    pending = o.onConfirm || null;
    overlay.hidden = false;
    okBtn.focus();
  }
  function close(back) {
    overlay.hidden = true; pending = null;
    if (back && opener && opener.isConnected && opener.focus) opener.focus();
    opener = null;
  }
  okBtn.addEventListener('click', function () { var fn = pending; close(false); if (fn) fn(); });
  cancel.addEventListener('click', function () { close(true); });
  overlay.addEventListener('click', function (e) { if (e.target === overlay) close(true); });
  // Its Esc is its own (defaultPrevented): a dialog under it (Apply this change) stays open.
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !overlay.hidden) { e.preventDefault(); close(true); } });

  function ask(el, go) {
    open({
      title:   el.getAttribute('data-confirm-title') || 'Are you sure?',
      message: el.getAttribute('data-confirm'),
      okLabel: el.getAttribute('data-confirm-ok') || 'Confirm',
      cancelLabel: el.getAttribute('data-confirm-cancel') || '',
      danger:  el.getAttribute('data-confirm-variant') === 'danger',
      onConfirm: go
    });
  }
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!(f instanceof HTMLFormElement) || !f.hasAttribute('data-confirm')) return;
    if (f.__sjOk) { f.__sjOk = false; return; }   // confirmed: this submit goes on (once)
    // Held until confirmed: an htmx form (hx-post) must not hear this submit either.
    e.preventDefault(); e.stopImmediatePropagation();
    var by = e.submitter || null;
    var cmd = by && by.getAttribute ? by.getAttribute('data-cmd') : null;
    ask(f, function () {
      // The stream re-renders the controls while the question is open, so the form held here may be gone
      // from the page (a detached form submits nothing): go on with its live twin, same action and method.
      var live = liveForm(f, cmd);
      if (!live) {
        if (window.sjToast) window.sjToast('This search changed while you were deciding. The page is up to date, so check its state and try again if it still applies.', 'info');
        return;
      }
      live.__sjOk = true;
      var btn = live === f ? by : (cmd ? live.querySelector('[data-cmd="' + cmd.replace(/"/g, '') + '"]') : null);
      if (live.requestSubmit) { if (btn && btn.isConnected) live.requestSubmit(btn); else live.requestSubmit(); } else live.submit();
    });
  }, true);
  function liveForm(f, cmd) {
    if (f.isConnected) return f;
    var act = f.getAttribute('action'), method = (f.getAttribute('method') || 'get').toLowerCase();
    var all = document.querySelectorAll('form[data-confirm]');
    for (var i = 0; i < all.length; i++) {
      var c = all[i];
      if (c.getAttribute('action') !== act || (c.getAttribute('method') || 'get').toLowerCase() !== method) continue;
      if (cmd && !c.querySelector('[data-cmd="' + cmd.replace(/"/g, '') + '"]')) continue;
      return c;
    }
    return null;
  }
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[data-confirm]');
    if (!a) return;
    e.preventDefault();
    ask(a, function () { window.location.href = a.href; });
  }, true);
  window.sjConfirm = function (message, onConfirm, o) { o = o || {}; open({ message: message, onConfirm: onConfirm, title: o.title, okLabel: o.okLabel, danger: o.danger }); };
})();

// ---- messages and the toast ----
// One component for what the server says (sj.css .msg): err | warn | info | ok. Errors and
// warnings are role="alert", info and success role="status". window.sjMsg(el, level, text,
// {dismiss}) fills or replaces a message in place; '' as the text clears it. A .msg-x button in
// any message dismisses it and moves focus to the next sensible control.
(function () {
  'use strict';
  var LEVELS = { error: 'err', err: 'err', warning: 'warn', warn: 'warn', info: 'info', success: 'ok', ok: 'ok' };
  function level(type) { return LEVELS[type] || 'ok'; }
  function paint(el, lvl, text, o) {
    o = o || {};
    el.classList.add('msg');
    ['err', 'warn', 'info', 'ok'].forEach(function (k) { el.classList.toggle(k, k === lvl); });
    el.setAttribute('role', lvl === 'err' || lvl === 'warn' ? 'alert' : 'status');
    el.textContent = String(text == null ? '' : text);
    if (o.dismiss) {
      var x = document.createElement('button');
      x.type = 'button'; x.className = 'msg-x'; x.setAttribute('aria-label', 'Dismiss'); x.title = 'Dismiss'; x.textContent = '✕';
      el.appendChild(x);
    }
    el.hidden = !text;
    return el;
  }
  window.sjMsg = function (el, type, text, o) {
    if (typeof el === 'string') el = document.getElementById(el);
    if (!el) return null;
    return paint(el, level(type), text, o);
  };
  document.addEventListener('click', function (e) {
    var x = e.target.closest && e.target.closest('.msg-x');
    if (!x) return;
    var m = x.closest('.msg'); if (!m) return;
    var next = m.nextElementSibling && m.nextElementSibling.querySelector ? m.nextElementSibling.querySelector('button, a, input, textarea, select') : null;
    if (m.id === 'sj-toast') m.hidden = true; else m.remove();
    (next || document.getElementById('main-content') || document.body).focus({ preventScroll: true });
  });

  // The toast: a page-level message for HTMX answers (HX-Trigger 'sj:toast' {message, type}).
  // Success and info leave after a few seconds; errors and warnings stay until dismissed.
  var toast = document.getElementById('sj-toast'), timer;
  window.sjToast = function (msg, type) {
    if (!toast) return;
    var lvl = level(type), sticky = lvl === 'err' || lvl === 'warn';
    paint(toast, lvl, msg, { dismiss: sticky });
    toast.classList.add('toast');
    clearTimeout(timer);
    if (!sticky) timer = setTimeout(function () { toast.hidden = true; }, 4000);
  };
  document.body.addEventListener('sj:toast', function (e) {
    var d = e.detail || {}; window.sjToast(d.message || 'Done', d.type);
  });
})();

// ---- Apply this change ----
// A change saved while a pass runs: the server answers with the dialog instead of saving
// (_apply_change, HX-Retarget #sj-apply). Here it opens; Apply submits the form the person saved
// again, with their choice as apply=next|existing|restart (and the same submit button, so a column
// menu's action goes with it); Cancel, Escape or a click beside it saves nothing. Stop and start
// over deletes what the search found, so its Apply asks once more (window.sjConfirm, with Start
// over's confirm and its row count from data-danger-confirm): only its OK sends apply=restart, with
// apply_confirmed=1 beside it (the server refuses a restart without it, from a page whose script
// never asked: ApplyChange::CONFIRMED); its Cancel or Escape goes back to this dialog with nothing sent.
(function () {
  'use strict';
  var host = document.getElementById('sj-apply');
  if (!host) return;
  var origin = null;   // the form that was saved, and the button it was saved with
  function originOf(cfg) {
    var elt = cfg && cfg.elt, evt = cfg && cfg.triggeringEvent;
    if (!elt || elt.tagName !== 'FORM' || host.contains(elt)) return null;
    return { form: elt, submitter: evt && evt.submitter && elt.contains(evt.submitter) ? evt.submitter : null };
  }
  document.addEventListener('htmx:beforeRequest', function (e) { var o = originOf((e.detail || {}).requestConfig); if (o) origin = o; });
  function close(back) {
    var o = origin;
    host.innerHTML = '';
    if (back && o && o.submitter && o.submitter.isConnected && o.submitter.focus) o.submitter.focus();
  }
  function sync(form) {
    var sel = form.querySelector('input[name="apply"]:checked'), ok = form.querySelector('[data-apply-ok]');
    if (!ok) return;
    var danger = !!(sel && sel.hasAttribute('data-danger'));
    ok.textContent = ok.getAttribute(danger ? 'data-label-danger' : 'data-label');
    ok.classList.toggle('danger', danger);
    ok.classList.toggle('primary', !danger);
  }
  document.addEventListener('htmx:afterSwap', function (e) {
    if (!e.detail || e.detail.target !== host) return;
    var form = host.querySelector('[data-apply-form]');
    if (!form) return;
    origin = originOf(e.detail.requestConfig) || origin;
    sync(form);
    var first = form.querySelector('input[name="apply"]:checked');
    if (first) first.focus();
  });
  host.addEventListener('change', function (e) { var f = e.target.closest && e.target.closest('[data-apply-form]'); if (f) sync(f); });
  host.addEventListener('click', function (e) {
    if ((e.target.closest && e.target.closest('[data-apply-cancel]')) || (e.target.matches && e.target.matches('[data-apply-wrap]'))) { e.preventDefault(); close(true); }
  });
  document.addEventListener('keydown', function (e) {
    // An Esc the confirm over it took (Stop and start over's) closes the confirm only.
    if (e.key === 'Escape' && !e.defaultPrevented && host.querySelector('[data-apply-form]')) { e.preventDefault(); close(true); }
  });
  host.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('[data-apply-form]');
    if (!f) return;
    e.preventDefault(); e.stopPropagation();
    var sel = f.querySelector('input[name="apply"]:checked');
    if (sel && sel.hasAttribute('data-danger')) {
      if (!window.sjConfirm) return;   // no second question to ask: nothing is deleted
      // Its Cancel gives the focus back to what had it: Apply, here, in every browser (Safari does not focus a clicked button).
      var ok = f.querySelector('[data-apply-ok]');
      if (ok && ok.focus) ok.focus();
      window.sjConfirm(sel.getAttribute('data-danger-confirm') || '', function () { send(sel, true); },
        { title: 'Stop and start over', okLabel: 'Delete and start over', danger: true });
      return;
    }
    send(sel);
  });
  // The form the person saved, sent again with the choice sel names (and, confirmed, the second OK).
  function send(sel, confirmed) {
    var o = origin;
    close(false);
    if (!sel || !o || !o.form.isConnected) return;
    var added = [['apply', sel.value]].concat(confirmed ? [['apply_confirmed', '1']] : []).map(function (kv) {
      var inp = document.createElement('input');
      inp.type = 'hidden'; inp.name = kv[0]; inp.value = kv[1];
      o.form.appendChild(inp);
      return inp;
    });
    var clean = function (ev) { if (ev.detail && ev.detail.elt === o.form) { added.forEach(function (inp) { inp.remove(); }); document.removeEventListener('htmx:afterRequest', clean); } };
    document.addEventListener('htmx:afterRequest', clean);
    var by = o.submitter && o.submitter.isConnected ? o.submitter : null;
    if (o.form.requestSubmit) { if (by) o.form.requestSubmit(by); else o.form.requestSubmit(); } else o.form.submit();
  }
})();

// ---- busy states: every control that calls the server shows it is working ----
// window.sjBusy.start(el, label) / stop(el). Applied by itself to:
//   - HTMX requests a person started (a click, a submit, a key): the submitter or the hx element
//     shows a spinner (and its data-busy label, e.g. "Saving…") and is aria-disabled, so it keeps
//     the keyboard focus but takes no second click; the region it swaps
//     gets aria-busy until the answer is in. A second submit while one is in flight is dropped.
//   - plain forms that leave the page: the submitter stays busy until the next page shows.
//   - export links (a[data-export-link], plain GET links the browser downloads natively): busy from
//     the click until the answer's sj_dl cookie shows the download started (or a minute passed).
//   - link-buttons (a.btn) to another page: busy until it loads.
// data-busy="off" opts a control out (the Details tabs: their pane dims instead).
// A request the server refuses or can't be reached shows an error toast unless a page script
// already showed one (detail.sjHandled). Focus goes back where it was, or to the first field
// in error, when a swap took the focused control away.
(function () {
  'use strict';
  var ICON_ONLY = /^\s*\S{0,2}\s*$/;
  function spinner() { var s = document.createElement('span'); s.className = 'spin'; s.setAttribute('aria-hidden', 'true'); return s; }
  function start(el, label) {
    if (!el || el.__sjBusy) return false;
    if (el.getAttribute('data-busy') === 'off') return true;
    label = label || el.getAttribute('data-busy') || '';
    el.__sjBusy = { html: el.innerHTML };
    el.classList.add('is-busy');
    el.setAttribute('aria-busy', 'true');
    if (!label && (ICON_ONLY.test(el.textContent) || el.classList.contains('circ') || el.classList.contains('ic'))) el.classList.add('busy-over');
    if (label) { el.textContent = label; }
    el.insertBefore(spinner(), el.firstChild);
    // aria-disabled, not disabled: a disabled button drops the keyboard focus. Clicks on it are
    // swallowed below, and the requests it would make are refused while it is busy.
    el.setAttribute('aria-disabled', 'true');
    return true;
  }
  function stop(el) {
    var b = el && el.__sjBusy;
    if (!b) return;
    el.__sjBusy = null;
    el.innerHTML = b.html;
    el.classList.remove('is-busy', 'busy-over');
    el.removeAttribute('aria-busy');
    el.removeAttribute('aria-disabled');
  }
  function stopAll() { document.querySelectorAll('.is-busy').forEach(stop); document.querySelectorAll('[aria-busy="true"]').forEach(function (r) { r.removeAttribute('aria-busy'); }); }
  window.sjBusy = { start: start, stop: stop, stopAll: stopAll, isBusy: function (el) { return !!(el && el.__sjBusy); } };

  function submitterOf(form, evt) {
    // The button that sent it, wherever it sits: a submit button outside the form, joined to it
    // by form="…" (the plan-ready card's Proceed), belongs to it as much as one inside.
    var s = evt && evt.submitter;
    if (s && (s.form === form || form.contains(s))) return s;
    var inside = form.querySelector('button[type="submit"], button:not([type]), input[type="submit"]');
    if (inside || !form.id) return inside;
    var outside = document.querySelectorAll('button[form], input[type="submit"][form]');
    for (var i = 0; i < outside.length; i++) {
      if (outside[i].form === form && (outside[i].tagName === 'INPUT' || (outside[i].getAttribute('type') || 'submit') === 'submit')) return outside[i];
    }
    return null;
  }
  // What a person did, as opposed to a poll or a script's background load.
  function byPerson(evt) { return !!evt && /^(click|submit|keydown|keyup|change|input)$/.test(evt.type); }

  // ---- HTMX ----
  var focusMemo = null, inflight = [];   // inflight: the requests that showed a busy state
  function memo(el) {
    if (!el) return null;
    return { id: el.id || '', name: el.getAttribute && el.getAttribute('name') || '', value: el.value || '', text: (el.textContent || '').trim() };
  }
  function findAgain(m, scope) {
    if (!m) return null;
    if (m.id) { var byId = document.getElementById(m.id); if (byId) return byId; }
    var cands = (scope || document).querySelectorAll('button, a, input, select, textarea');
    for (var i = 0; i < cands.length; i++) {
      var c = cands[i];
      if (m.name && c.getAttribute('name') === m.name && (c.value || '') === m.value) return c;
      if (!m.name && m.text && (c.textContent || '').trim() === m.text) return c;
    }
    return null;
  }
  document.addEventListener('htmx:beforeRequest', function (e) {
    var d = e.detail || {}, elt = d.elt, cfg = d.requestConfig || {}, evt = cfg.triggeringEvent;
    if (!elt) return;
    // A poll ("every 5s", "load") is the page keeping itself current: nothing to show.
    var poll = !evt && /\b(every|load|revealed|intersect)\b/.test(elt.getAttribute('hx-trigger') || '');
    var ctl = null;
    if (byPerson(evt)) ctl = elt.tagName === 'FORM' ? submitterOf(elt, evt) : elt;
    else if (!evt && !poll && elt.tagName === 'BUTTON') ctl = elt;   // htmx.ajax(…, {source: button})
    if (ctl && ctl.__sjBusy) { e.preventDefault(); return; }   // already on its way: no double submit
    if (elt.tagName === 'FORM' && elt.__sjInFlight) { e.preventDefault(); return; }
    // Where the focus is, taken before the busy label replaces the control's words.
    if (ctl || byPerson(evt)) focusMemo = memo(document.activeElement && document.activeElement !== document.body ? document.activeElement : ctl);
    if (ctl) start(ctl);
    if (elt.tagName === 'FORM') elt.__sjInFlight = true;
    var target = poll ? null : d.target;
    if (target) target.setAttribute('aria-busy', 'true');
    elt.__sjReq = { elt: elt, ctl: ctl, target: target };
    inflight.push(elt.__sjReq);
  });
  function finish(r) {
    var i = inflight.indexOf(r); if (i >= 0) inflight.splice(i, 1);
    r.elt.__sjReq = null; r.elt.__sjInFlight = false;
    if (r.ctl) stop(r.ctl);
    if (r.target) r.target.removeAttribute('aria-busy');
  }
  document.addEventListener('htmx:afterRequest', function (e) {
    var elt = e.detail && e.detail.elt;
    if (elt && elt.__sjReq) finish(elt.__sjReq);
  });
  // A form the answer replaced (a Setup group swapping its pane) fires afterRequest where the
  // document can't hear it: once something settles, finish every request whose form is gone.
  document.addEventListener('htmx:afterSettle', function () {
    inflight.slice().forEach(function (r) { if (!r.elt.isConnected) finish(r); });
  });
  document.addEventListener('htmx:afterSettle', function (e) {
    var a = document.activeElement;
    if (!focusMemo || (a && a !== document.body && a.isConnected)) { focusMemo = null; return; }
    var scope = e.detail && e.detail.target && e.detail.target.isConnected ? e.detail.target : document;
    var to = scope.querySelector('[aria-invalid="true"]') || findAgain(focusMemo, scope) || findAgain(focusMemo, document);
    focusMemo = null;
    if (to && to.focus) to.focus({ preventScroll: false });
  });
  // An answer the page can't use, or no answer at all: say so, once.
  function failed(e, text) {
    var d = e.detail || {};
    setTimeout(function () { if (!d.sjHandled && window.sjToast) window.sjToast(text, 'error'); }, 0);
  }
  document.addEventListener('htmx:responseError', function (e) {
    var x = e.detail && e.detail.xhr, code = x ? x.status : 0;
    // A change the server held back (InFlight: the search plans, or another change is on its way): its own plain words.
    var said = code === 409 && x && /^text\/plain/i.test(x.getResponseHeader('Content-Type') || '') ? String(x.responseText || '').trim() : '';
    if (said) { e.detail.sjHandled = true; if (window.sjToast) window.sjToast(said.slice(0, 300), 'warning'); return; }
    failed(e, code === 404 ? "That isn't there any more. Reload the page." : code >= 500 ? 'The server ran into a problem (' + code + '). Try again in a moment.' : "That didn't go through (" + code + '). Reload the page and try again.');
  });
  document.addEventListener('htmx:sendError', function (e) { failed(e, "Couldn't reach ScourJet. Check your connection and try again."); });
  document.addEventListener('htmx:timeout', function (e) { failed(e, 'The server took too long to answer. Try again.'); });

  // A busy control does nothing more until the server has answered.
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('.is-busy');
    if (b) { e.preventDefault(); e.stopImmediatePropagation(); }
  }, true);

  // ---- plain forms and links that leave the page ----
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!(f instanceof HTMLFormElement) || e.defaultPrevented) return;   // htmx and the confirm dialog take their own
    if ((f.method || 'get').toLowerCase() === 'get') return;   // filters
    if (f.__sjInFlight) { e.preventDefault(); return; }
    var by = submitterOf(f, e);
    f.__sjInFlight = true;
    start(by);
  });
  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target.closest && e.target.closest('a[href]');
    if (!a || a.target === '_blank') return;
    if (a.hasAttribute('data-export-link')) { download(a); return; }   // the browser follows it: never prevented
    var href = a.getAttribute('href') || '';
    if (!a.classList.contains('btn') || href.charAt(0) === '#' || a.hasAttribute('data-details') || a.origin !== location.origin) return;
    if (a.pathname === location.pathname && a.search === location.search) return;
    start(a);
  });
  window.addEventListener('pageshow', function (e) {
    if (e.persisted) { stopAll(); document.querySelectorAll('form').forEach(function (f) { f.__sjInFlight = false; }); }
  });

  // An export: a plain link the browser follows and downloads itself (Content-Disposition:
  // attachment), the only way mobile browsers save files reliably (a script-made blob download is
  // dropped or opened instead). The click is never blocked; the link gets a fresh dl token, the
  // server answers with the cookie sj_dl=<token>, and the busy state ends when it shows (the
  // download started), or after a minute with no message (the file may still have come).
  function download(a) {
    if (a.__sjBusy) return;
    var token = '';
    var abc = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    var rnd = window.crypto && window.crypto.getRandomValues ? window.crypto.getRandomValues(new Uint8Array(16)) : null;
    for (var i = 0; i < 16; i++) { token += abc.charAt((rnd ? rnd[i] : Math.floor(Math.random() * 256)) % abc.length); }
    try {
      var u = new URL(a.href, location.href);
      u.searchParams.set('dl', token);
      a.href = u.pathname + u.search;   // read by the browser when it follows the link, after this handler
    } catch (err) { return; }
    var name = a.getAttribute('data-export-name') || '';
    start(a, a.getAttribute('data-busy') || 'Preparing…');
    var tries = 0;
    var timer = setInterval(function () {
      tries++;
      var got = document.cookie.split(';').some(function (c) { return c.trim() === 'sj_dl=' + token; });
      if (!got && tries < 240) return;   // every 250 ms, for up to a minute
      clearInterval(timer);
      stop(a);
      if (got) {
        document.cookie = 'sj_dl=; Max-Age=0; Path=/; SameSite=Lax';
        if (window.sjToast) window.sjToast(name !== '' ? 'Downloaded ' + name + '.' : 'Download started.', 'success');
      }
    }, 250);
  }
  window.sjBusy.download = download;
})();

// ---- one change at a time (docs/ui/in-flight-actions.md) ----
// While the command center's message waits for its answer, while the search plans, or while another change to it is on its
// way, the controls that would change the search wait with it: disabled and aria-disabled, their title saying why ("Waiting
// for the answer", "Planning…", "Saving your change…"), and back as they were once the answer is in or the request failed,
// timed out or was given up. What only reads never waits for a message or a change: views, Export, the spend, Share, marks,
// a notice's OK, and Stop, the way out. The controls that wait: each submit button of a form posting to a route that changes
// the search (the routes InFlight guards on the server), each button joined to one (form="…"), the plan card's pencils, and a feed button that
// sends through the prompt (a question's option, "Send it as a change", "Ask it as a question"); a column's Hide and Show
// only change the view. A guarded htmx request sent anyway (a key, a script) is cancelled before it leaves (htmx:confirm,
// before any busy state), and said. Never stuck: a message is given up after two minutes and a change after one
// (window.sjHoldMs overrides both: tests), with a message; a page shown again past that, or brought back from the
// back-forward cache, lets go at once.
// The workbook header's controls over the rows (ON_ROWS: Share, Export, the row views, Complete only, Select and its bulk
// marks, and the Share dialog's Create link and Update) wait while the search plans or a change to its plan is on its way
// ("Planning…"); Share and Export also while the table has no row ("Nothing to export yet"), and come back with the first
// one. During a run with rows they stay: a partial export is useful. The server says the same (RowsOut).
// window.sjHold = { reason(): why controls wait now ('' for none), guarded(url), blocks(form, submitter), disable(el, on) }.
(function () {
  'use strict';
  var ANSWER = 'Waiting for the answer', PLANNING = 'Planning…', SAVING = 'Saving your change…', EMPTY = 'Nothing to export yet';
  // What a request held back says (the server's own words: InFlight).
  var SAID = {};
  SAID[ANSWER] = 'Your last message is still being answered. Try again when the answer is in.';
  SAID[PLANNING] = "The plan is being made. Try again when it's ready.";
  SAID[SAVING] = 'Another change to this search is still being saved. Try again in a moment.';
  var GIVEN_UP = { answer: 'No answer came back in time, so the message was given up. Your words are back in the box. Try again.',
    change: 'The change took too long to answer, so it was given up. Reload the page to see where the search stands.' };
  var GUARDED = /^\/datasets\/[^/?#]+\/(assist(\/[^/?#]+\/[^/?#]+)?|search\/(?!stop$|later$)[a-z-]+|plan-card\/[a-z]+|adjustments\/undo|proposals|suggestions\/[0-9a-f]{12}\/(?:accept|reject|undo)|notes\/[^/?#]+\/delete|start-over|schema|settings|duplicates|steer|plan\/draft|review|delete)$|^\/plans\/[^/?#]+\/(edit|approve)$/;
  var STOP = /^\/datasets\/[^/?#]+\/search\/stop$/;
  var PLANS = /\/(search\/answer|plan-card\/(assumed|change))$/;   // these plan again: "Planning…" while on their way
  var EXTRA = '#plan-card [data-pc-edit], #plan-card [data-pc-edit-of], [data-cc-say], [data-cc-resend], [data-cc-ask]';
  var CANDIDATES = 'button, input[type="submit"], ' + EXTRA;
  var ROWS_OUT = '#wb-share, #wb-export > [data-menu]';
  var ON_ROWS = ROWS_OUT + ', .wb-filters button, [data-select-mode], #wb-bulk button[name="mark"], '
    + '#share-dlg form[hx-post$="/share"] button[type="submit"], #share-dlg form[hx-post$="/update"] button[type="submit"]';

  function pathOf(u) { try { return new URL(String(u || ''), location.href).pathname; } catch (e) { return ''; } }
  function guarded(u) { return GUARDED.test(pathOf(u)); }
  function formUrl(f) { return f.getAttribute('hx-post') || ((f.getAttribute('method') || '').toLowerCase() === 'post' ? f.getAttribute('action') || '' : ''); }
  // A column's Hide and Show (the header menu) post to the columns' route but only change the view.
  function viewOnly(by) { return !!by && by.name === 'column_menu' && (by.value === 'hide' || by.value === 'show'); }
  function isSubmit(b) { return b.tagName === 'INPUT' ? b.type === 'submit' : (b.getAttribute('type') || 'submit').toLowerCase() === 'submit'; }
  function waits(el) {
    if (el.closest('#wb-rows')) return false;   // a row's own buttons are marks: they never wait
    if (el.matches(EXTRA)) return true;
    if (el.hasAttribute('hx-post')) return guarded(el.getAttribute('hx-post'));
    if (el.tagName !== 'BUTTON' && el.tagName !== 'INPUT') return false;
    if (!isSubmit(el) || !el.form || viewOnly(el)) return false;
    return guarded(formUrl(el.form));
  }

  var holds = [];   // the requests on their way that hold the others: {xhr, kind: 'answer'|'change', reason, until}
  var held = new Set();
  function planning() { var s = document.getElementById('wb-state'); return !!s && s.getAttribute('data-status') === 'planning'; }
  function reason() {
    for (var i = 0; i < holds.length; i++) { if (holds[i].kind === 'answer') return ANSWER; }
    for (var j = 0; j < holds.length; j++) { if (holds[j].reason === PLANNING) return PLANNING; }
    if (holds.length) return SAVING;
    return planning() ? PLANNING : '';
  }
  // The search plans, or a request that plans again is on its way (whatever else is).
  function planningNow() {
    for (var i = 0; i < holds.length; i++) { if (holds[i].reason === PLANNING) return true; }
    return planning();
  }
  // The workbook's table has no row found yet: its count (the server's, then the rows the stream adds or takes away) says 0.
  function noRows() {
    var c = document.getElementById('wb-count');
    return !!c && (parseInt(String(c.textContent).replace(/[^0-9]/g, ''), 10) || 0) === 0;
  }
  // Why $el waits now ('' when it does not).
  function whyFor(el) {
    var why = waits(el) ? reason() : '';
    if (why || !el.matches(ON_ROWS)) return why;
    if (planningNow()) return PLANNING;
    return el.matches(ROWS_OUT) && noRows() ? EMPTY : '';
  }

  function hold(el, why) {
    if (!el.__sjHeld) el.__sjHeld = { title: el.getAttribute('title'), aria: el.getAttribute('aria-disabled'), disabled: !!el.disabled };
    // A menu whose button waits closes (Export's: its links would take the rows out).
    if (el.hasAttribute('data-menu') && window.sjMenuClose) window.sjMenuClose(el);
    if ('disabled' in el) el.disabled = true;
    el.setAttribute('aria-disabled', 'true');
    el.setAttribute('title', why);
    el.setAttribute('data-held', '');
    held.add(el);
  }
  function letGo(el) {
    var m = el.__sjHeld;
    held.delete(el);
    el.__sjHeld = null;
    el.removeAttribute('data-held');
    if (!m) return;
    if ('disabled' in el) el.disabled = m.disabled;
    if (m.aria === null) el.removeAttribute('aria-disabled'); else el.setAttribute('aria-disabled', m.aria);
    if (m.title === null) el.removeAttribute('title'); else el.setAttribute('title', m.title);
  }
  function apply() {
    held.forEach(function (el) { if (!el.isConnected || el.classList.contains('is-busy') || !whyFor(el)) letGo(el); });
    var why = reason(), rows = planningNow() || noRows();
    if (!why && !rows) return;
    document.querySelectorAll(why ? (rows ? CANDIDATES + ', ' + ON_ROWS : CANDIDATES) : ON_ROWS).forEach(function (el) {
      // The control whose request is on its way keeps its own busy state (spinner, focus): sjBusy's.
      if (el.classList.contains('is-busy')) return;
      var w = whyFor(el);
      if (!w || (el.__sjHeld && el.getAttribute('title') === w)) return;
      hold(el, w);
    });
  }
  var queued = false;
  function soon() { if (queued) return; queued = true; Promise.resolve().then(function () { queued = false; apply(); }); }

  // ---- the requests that hold the others ----
  var timer = 0;
  function schedule() {
    clearTimeout(timer);
    if (!holds.length) return;
    var next = Math.min.apply(null, holds.map(function (h) { return h.until; }));
    timer = setTimeout(expire, Math.max(50, next - Date.now()));
  }
  function drop(h) {
    var i = holds.indexOf(h);
    if (i >= 0) holds.splice(i, 1);
    schedule();
    soon();
  }
  // Past its deadline: given up (aborted: htmx, sjBusy and the composer clean up as for any failed request), and said.
  function expire() {
    var now = Date.now();
    holds.slice().forEach(function (h) {
      if (h.xhr && h.xhr.readyState === 4) { drop(h); return; }
      if (h.until > now) return;
      drop(h);
      try { if (h.xhr) h.xhr.abort(); } catch (err) { /* already over */ }
      if (window.sjToast) window.sjToast(GIVEN_UP[h.kind], 'error');
    });
    schedule();
  }
  function limit(kind) { var t = +window.sjHoldMs; return t > 0 ? t : (kind === 'answer' ? 120000 : 60000); }
  function person(evt) { return !!evt && /^(click|submit|keydown|keyup|change|input)$/.test(evt.type); }

  // A guarded request while controls wait: cancelled before it leaves, and said.
  document.addEventListener('htmx:confirm', function (e) {
    var d = e.detail || {}, by = d.triggeringEvent && d.triggeringEvent.submitter;
    // A header control over the rows that waits sends nothing either (Share's dialog does not open).
    if (d.elt && d.elt.matches && d.elt.matches(ON_ROWS) && d.elt.hasAttribute('data-held')) { e.preventDefault(); return; }
    if (String(d.verb || '').toLowerCase() === 'get' || !guarded(d.path) || viewOnly(by)) return;
    var why = reason();
    if (!why) return;
    e.preventDefault();
    if (person(d.triggeringEvent) && window.sjToast) window.sjToast(SAID[why], 'info');
  });
  // A plain form that leaves the page (Start over, Delete) alike, once its confirm, if any, said yes.
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!(f instanceof HTMLFormElement) || f.hasAttribute('hx-post') || e.defaultPrevented || !window.sjHold.blocks(f, e.submitter)) return;
    e.preventDefault(); e.stopImmediatePropagation();
    if (window.sjToast) window.sjToast(SAID[reason()], 'info');
  }, true);
  document.addEventListener('htmx:beforeSend', function (e) {
    var d = e.detail || {}, cfg = d.requestConfig || {}, path = pathOf(cfg.path), by = cfg.triggeringEvent && cfg.triggeringEvent.submitter;
    if (String(cfg.verb || '').toLowerCase() === 'get' || !(guarded(path) || STOP.test(path)) || viewOnly(by) || !d.xhr) return;
    var kind = d.elt && d.elt.id === 'cmp-form' ? 'answer' : 'change';
    holds.push({ xhr: d.xhr, kind: kind, reason: kind === 'answer' ? ANSWER : (PLANS.test(path) ? PLANNING : SAVING), until: Date.now() + limit(kind) });
    schedule();
    apply();   // now, not after a tick: nothing else can be pressed meanwhile
  });
  document.addEventListener('htmx:afterRequest', function (e) {
    var x = e.detail && e.detail.xhr;
    holds.slice().forEach(function (h) { if (h.xhr === x) drop(h); });
  });
  // A request whose form its answer replaced is over even when the document did not hear it end.
  function settle() { holds.slice().forEach(function (h) { if (h.xhr && h.xhr.readyState === 4) drop(h); }); soon(); }
  document.addEventListener('htmx:afterSettle', settle);
  document.addEventListener('sj:state', soon);
  document.addEventListener('sj:feed-refresh', soon);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { expire(); soon(); } });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { holds = []; schedule(); soon(); } });
  // What the page draws again while controls wait (a region swapped, the feed, a pane) waits too; the rows never hold anything,
  // but the count they change does (Share and Export, when it comes to 0 or leaves it).
  new MutationObserver(function (records) {
    if (!holds.length && !held.size && !planning() && !noRows()) return;
    for (var i = 0; i < records.length; i++) {
      var t = records[i].target;
      if (!(t.closest && t.closest('#wb-rows'))) { soon(); return; }
    }
  }).observe(document.documentElement, { childList: true, subtree: true });

  window.sjHold = {
    reason: reason,
    guarded: guarded,
    blocks: function (form, by) { return !!form && !!reason() && guarded(formUrl(form)) && !viewOnly(by); },
    // A control a script turns off (the bulk marks with no row picked): aria-disabled, not disabled, so it keeps the keyboard
    // focus (its script drops the click). Kept under a hold, put back with it.
    disable: function (el, on) {
      var v = on ? 'true' : null;
      if (el.__sjHeld) { el.__sjHeld.aria = v; return; }
      if (v) el.setAttribute('aria-disabled', v); else el.removeAttribute('aria-disabled');
    }
  };
  apply();
})();

// ---- polls that wait while a menu is open ----
// [data-poll-unless-open="#menu"]: an hx-trigger "every Ns" poll skips its turn while that menu
// is open (a trigger filter would need eval, which the page's CSP refuses).
document.addEventListener('htmx:confirm', function (e) {
  var elt = e.detail && e.detail.elt, sel = elt && elt.getAttribute && elt.getAttribute('data-poll-unless-open');
  if (!sel) return;
  var m = document.querySelector(sel);
  if (m && !m.hidden) e.preventDefault();
});

// ---- notifications: the bell's badge and panel stay current, and each new one is toasted ----
// Polls the bell's [data-notif-feed] (GET /notifications) every 15s while the tab is visible; the
// same answer carries how many searches run now, for the top bar's "2 running".
// Two states, kept by the server per account (NotificationStore), so they hold across devices:
//   seen  the panel was opened while it was in it. The badge counts the ones not seen, and clears
//         when the panel opens (POST /notifications/seen, upto: the newest one it shows).
//   read  it was opened (in the panel, or its toast's Open), or Mark all as read was pressed (POST
//         /notifications/read). Until then it keeps its dot, bolder title and "Unread:" in its name.
// Each says when it happened in words ("5 min ago"), its exact time in the title of its <time>
// (hover, or a long press on a phone); the words are brought up to date on every tick of the poll
// and when the panel opens, from the page's clock, with no request of their own.
// Records already on the page when it loaded are known; anything newer and not seen gets a toast
// with a link to its search. #notifications in the URL opens the panel.
(function () {
  'use strict';
  var bell = document.querySelector('[data-notif-feed]');
  if (!bell) return;
  var feed = bell.getAttribute('data-notif-feed');
  var btn = bell.querySelector('[data-menu]');
  var list = document.getElementById('bellList');
  var stack = document.getElementById('sj-ntoasts');
  var allBtn = document.querySelector('[data-notif-all]');
  var EVERY = 15000, timer = null, busy = false;
  var known = {};
  var items = [];   // the latest feed, newest first, as this page knows it
  var unseen = +bell.getAttribute('data-unseen') || 0, unread = +bell.getAttribute('data-unread') || 0;
  var told = {};    // id -> 'seen' | 'read' this page has told the server: a poll it answered before it had them keeps them

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  }
  function post(url, body) {
    return fetch(url, { method: 'POST', body: body, keepalive: true, credentials: 'same-origin',
      headers: window.sjCsrfHeaders({ 'X-Requested-With': 'fetch' }) }).then(function (r) { return r.ok; }, function () { return false; });
  }

  // ---- when, in words (RelativeTime.php says the same; this is the reader's own time zone) ----
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function day(d) { return new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime(); }
  function words(iso, now) {
    var t = Date.parse(iso);
    if (isNaN(t)) return '';
    var s = Math.floor((now - t) / 1000);
    if (s < 60) return 'just now';
    var m = Math.floor(s / 60);
    if (m < 60) return m + ' min ago';
    var h = Math.floor(m / 60);
    if (h < 24) return h + ' h ago';
    var d = new Date(t), n = new Date(now), days = Math.round((day(n) - day(d)) / 86400000);
    if (days <= 1) return 'yesterday';
    if (days < 7) return days + ' days ago';
    return MONTHS[d.getMonth()] + ' ' + d.getDate() + (d.getFullYear() === n.getFullYear() ? '' : ', ' + d.getFullYear());
  }
  function exact(iso) {
    var t = Date.parse(iso);
    if (isNaN(t)) return '';
    var d = new Date(t), p = function (x) { return (x < 10 ? '0' : '') + x; };
    return MONTHS[d.getMonth()] + ' ' + d.getDate() + ', ' + d.getFullYear() + ', ' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  // Its accessible name: unread or not, the title, the line and when.
  function said(n, w) {
    var body = String(n.body || '').trim();
    return [(n.read ? '' : 'Unread: ') + (n.title || 'Update') + '.', body === '' ? '' : (/[.!?]$/.test(body) ? body : body + '.'), w ? w + '.' : '']
      .filter(Boolean).join(' ');
  }
  function find(id) { for (var i = 0; i < items.length; i++) { if (items[i].id === id) return items[i]; } return null; }
  // An item of the panel as it shows now (its name follows its look).
  function shown(a) {
    return { read: !a.classList.contains('unread'), title: (a.querySelector('b') || {}).textContent || '', body: (a.querySelector('b + span') || {}).textContent || '' };
  }
  // Brings every "when" in the panel up to date (and the names that say it).
  function refreshTimes() {
    if (!list) return;
    var now = Date.now();
    list.querySelectorAll('a.nitem[data-id]').forEach(function (a) {
      var t = a.querySelector('time.nwhen');
      if (!t) return;
      var w = words(t.getAttribute('datetime'), now);
      if (t.textContent !== w) t.textContent = w;
      var x = exact(t.getAttribute('datetime'));
      if (t.title !== x) t.title = x;
      a.setAttribute('aria-label', said(shown(a), w));
    });
  }

  // Unread ones look apart without colour alone: a dot, a bolder title, a faint tint, and
  // "Unread:" in the accessible name; "New" above the ones not seen and "Earlier" above the rest.
  function item(n) {
    var a = el('a', 'nitem' + (n.read ? '' : ' unread') + (n.resolved ? ' handled' : ''));
    a.href = n.url || '/searches';
    a.setAttribute('data-id', n.id);
    if (!n.seen && !n.read) a.setAttribute('data-new', '');
    if (!n.read) { var dot = el('i', 'ndot'); dot.setAttribute('aria-hidden', 'true'); a.appendChild(dot); }
    a.appendChild(el('span', 'st ' + (n.pillClass || 'done'), n.pill || 'Done'));
    a.appendChild(el('b', '', n.title || 'Update'));
    a.appendChild(el('span', '', n.body || ''));
    var w = words(n.ts || '', Date.now());
    if (w) { var t = el('time', 'nwhen', w); t.setAttribute('datetime', n.ts); t.title = exact(n.ts); a.appendChild(t); }
    a.setAttribute('aria-label', said(n, w));
    return a;
  }
  function render() {
    if (allBtn) allBtn.hidden = unread <= 0;
    if (!list) return;
    list.textContent = '';
    if (!items.length) { list.appendChild(el('div', 'empty', 'No notifications yet. Finished searches and searches that need you show up here.')); return; }
    var fresh = items.filter(function (n) { return !n.seen && !n.read; }), earlier = items.filter(function (n) { return n.seen || n.read; });
    var both = fresh.length && earlier.length;
    if (both) list.appendChild(el('div', 'nsec', 'New'));
    fresh.forEach(function (n) { list.appendChild(item(n)); });
    if (both) list.appendChild(el('div', 'nsec', 'Earlier'));
    earlier.forEach(function (n) { list.appendChild(item(n)); });
  }
  function setBadge() {
    var badge = btn.querySelector('[data-menu-badge]');
    if (unseen > 0) {
      if (!badge) { badge = el('span', 'badge n'); badge.setAttribute('data-menu-badge', ''); btn.appendChild(badge); }
      badge.textContent = unseen > 99 ? '99+' : String(unseen);
      btn.setAttribute('aria-label', 'Notifications, ' + unseen + ' new');
    } else {
      if (badge) badge.remove();
      btn.setAttribute('aria-label', 'Notifications');
    }
  }
  // One turned read in the open panel: its look changes in place (nothing moves under the pointer).
  function showRead(a) {
    if (!a || !a.classList.contains('unread')) return;
    a.classList.remove('unread');
    var dot = a.querySelector('.ndot');
    if (dot) dot.remove();
    var t = a.querySelector('time.nwhen');
    a.setAttribute('aria-label', said(shown(a), t ? t.textContent : ''));
  }
  // Reads one (told once); resolves when the server has it.
  function readOne(id) {
    var n = find(id);
    if (told[id] === 'read' || (n && n.read)) return Promise.resolve(true);
    told[id] = 'read';
    if (n) { if (!n.seen) unseen = Math.max(0, unseen - 1); n.seen = n.read = true; }
    unread = Math.max(0, unread - 1);
    var body = new URLSearchParams();
    body.append('ids[]', id);
    setBadge();
    if (allBtn) allBtn.hidden = unread <= 0;
    return post('/notifications/read', body);
  }
  // A plain click on a link that reads one leaves once the server has it (at most 800 ms later),
  // so the next page already draws it read. A click to another tab or window goes as it is.
  function follow(e, a, sent) {
    if (e.type !== 'click' || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.defaultPrevented || (a.target && a.target !== '_self')) return;
    e.preventDefault();
    var href = a.href, gone = false, leave = function () { if (!gone) { gone = true; location.href = href; } };
    sent.then(leave, leave);
    setTimeout(leave, 800);
  }

  // The items as the server drew them.
  if (list) {
    list.querySelectorAll('a.nitem[data-id]').forEach(function (a) {
      var t = a.querySelector('time.nwhen');
      items.push({ id: a.getAttribute('data-id'), seen: !a.hasAttribute('data-new'), read: !a.classList.contains('unread'), resolved: a.classList.contains('handled'),
        url: a.getAttribute('href'), ts: t ? t.getAttribute('datetime') : '', title: (a.querySelector('b') || {}).textContent || '', body: (a.querySelector('b + span') || {}).textContent || '',
        pill: (a.querySelector('.st') || {}).textContent || '', pillClass: ((a.querySelector('.st') || {}).className || 'st done').replace(/^st\s*/, '') });
      known[a.getAttribute('data-id')] = true;
    });
    // The server drew the words in UTC: the reader's own zone from here on.
    refreshTimes();
  }

  function isOpen() { return btn.getAttribute('aria-expanded') === 'true'; }
  // Opening the panel: everything it shows (and anything older) is seen, so the badge clears at
  // once. The panel keeps "New" over them while it stays open; they move under "Earlier" after.
  function opened() {
    refreshTimes();
    var fresh = items.filter(function (n) { return !n.seen; });
    if (!items.length || (!fresh.length && unseen <= 0)) return;
    var before = unseen;
    fresh.forEach(function (n) { n.seen = true; told[n.id] = told[n.id] || 'seen'; });
    unseen = 0;
    setBadge();
    var body = new URLSearchParams();
    body.append('upto', items[0].id);
    post('/notifications/seen', body).then(function (ok) {
      if (ok) return;
      fresh.forEach(function (n) { if (told[n.id] === 'seen') { delete told[n.id]; if (!n.read) n.seen = false; } });
      unseen = Math.max(unseen, before);
      setBadge();
    });
  }
  if (btn) {
    new MutationObserver(function () {
      if (isOpen()) { opened(); } else { hideTip(); render(); refreshTimes(); }
    }).observe(btn, { attributes: true, attributeFilter: ['aria-expanded'] });
  }

  // Opening one reads it (a click, or a middle click to a new tab). A long press shows its time instead.
  function opening(e) {
    var a = e.target.closest && e.target.closest('#bellList a.nitem[data-id]');
    if (!a) return;
    if (pressed) { e.preventDefault(); pressed = false; return; }
    var id = a.getAttribute('data-id'), n = find(id), unreadHere = a.classList.contains('unread') || (n && !n.read);
    showRead(a);
    if (unreadHere && told[id] !== 'read') follow(e, a, readOne(id));
  }
  document.addEventListener('click', opening);
  document.addEventListener('auxclick', function (e) { if (e.button === 1) opening(e); });
  document.addEventListener('click', function (e) {
    var all = e.target.closest && e.target.closest('[data-notif-all]');
    if (!all) return;
    e.preventDefault();
    var body = new URLSearchParams();
    body.append('all', '1');
    post('/notifications/read', body).then(function (ok) {
      if (!ok) { if (window.sjToast) window.sjToast("Couldn't mark them as read. Try again.", 'error'); return; }
      items.forEach(function (n) { n.seen = n.read = true; told[n.id] = 'read'; });
      unseen = 0; unread = 0;
      setBadge();
      if (list) list.querySelectorAll('a.nitem.unread').forEach(showRead);
      all.hidden = true;
      if (window.sjAnnounce) window.sjAnnounce('All notifications marked as read.');
      if (!isOpen()) render();
    });
  });

  // A long press on the time (a phone has no hover) shows the exact date and time beside it; the
  // press does not open the notification. Gone at the next touch, after 5 s, or when the panel closes.
  var press = null, pressed = false, tip = null, tipTimer = null;
  function hideTip() { clearTimeout(tipTimer); if (tip) { tip.remove(); tip = null; } }
  if (list) {
    list.addEventListener('touchstart', function (e) {
      hideTip();
      pressed = false;
      var t = e.target.closest && e.target.closest('time.nwhen');
      if (!t) return;
      clearTimeout(press);
      press = setTimeout(function () {
        pressed = true;
        tip = el('span', 'ntip', t.title);
        tip.setAttribute('role', 'tooltip');
        var a = t.closest('a.nitem');
        a.appendChild(tip);
        // Beside the time, on its line; above it when the line has no room.
        var x = t.offsetLeft + t.offsetWidth + 8, y = t.offsetTop + (t.offsetHeight - tip.offsetHeight) / 2;
        if (x + tip.offsetWidth > a.clientWidth - 4) { x = Math.max(0, Math.min(t.offsetLeft, a.clientWidth - tip.offsetWidth)); y = t.offsetTop - tip.offsetHeight - 4; }
        tip.style.left = x + 'px';
        tip.style.top = y + 'px';
        tipTimer = setTimeout(hideTip, 5000);
      }, 500);
    }, { passive: true });
    ['touchmove', 'touchcancel'].forEach(function (ev) { list.addEventListener(ev, function () { clearTimeout(press); }, { passive: true }); });
    list.addEventListener('touchend', function (e) { clearTimeout(press); if (pressed) e.preventDefault(); });
    list.addEventListener('contextmenu', function (e) { if (e.target.closest && e.target.closest('time.nwhen')) e.preventDefault(); });
  }

  function toast(n) {
    if (!stack) return;
    var t = el('div', 'ntoast card');
    t.appendChild(el('span', 'st ' + (n.pillClass || 'done'), n.pill || 'Done'));
    var txt = el('div', 'nt');
    txt.appendChild(el('b', '', n.title || 'Update'));
    txt.appendChild(el('span', '', n.body || ''));
    t.appendChild(txt);
    if (n.url) {
      var go = el('a', 'btn sm', 'Open'); go.href = n.url;
      go.addEventListener('click', function (e) { if (!n.read && told[n.id] !== 'read') follow(e, go, readOne(n.id)); });   // its action: read
      t.appendChild(go);
    }
    var x = el('button', 'x', '✕');
    x.type = 'button'; x.setAttribute('aria-label', 'Dismiss'); x.title = 'Dismiss';
    x.addEventListener('click', function () { t.remove(); });
    t.appendChild(x);
    stack.appendChild(t);
    while (stack.children.length > 3) stack.removeChild(stack.firstChild);
    setTimeout(function () { if (t.isConnected) t.remove(); }, 12000);
  }
  // The top bar's "2 running" (the layout's [data-running]): the count from the same poll, hidden at 0.
  var runningEl = document.querySelector('[data-running]');
  function setRunning(n) {
    if (!runningEl || typeof n !== 'number' || n < 0) return;
    var c = runningEl.querySelector('.rn');
    if (c) c.textContent = String(n);
    runningEl.setAttribute('aria-label', n + ' running, show ' + (n === 1 ? 'the search' : 'the searches'));   // starts with what it shows (WCAG 2.5.3)
    runningEl.hidden = n === 0;
  }
  function apply(data) {
    setRunning(data.running);
    var fresh = [], backSeen = 0, backRead = 0;
    items = (data.items || []).map(function (n) {
      var s = told[n.id];
      // What this page told the server and it had not stored yet when it answered.
      if (s && !n.seen) { n.seen = true; backSeen++; }
      if (s === 'read' && !n.read) { n.read = true; backRead++; }
      if (!known[n.id] && !n.seen) fresh.push(n);
      known[n.id] = true;
      return n;
    });
    unseen = Math.max(0, (+data.unseen || 0) - backSeen);
    unread = Math.max(0, (+data.unread || 0) - backRead);
    setBadge();
    // The open panel stays as it is (nothing moves under the pointer): it takes the new ones when it closes.
    if (!isOpen()) render(); else if (allBtn) allBtn.hidden = unread <= 0;
    refreshTimes();
    fresh.slice(0, 3).reverse().forEach(toast);
  }
  // On a search's page, in view: the decision it shows (plan ready, waiting for your OK, out of
  // credits) is read, so its notification turns read without a toast (handled only once made).
  var onSearch = (location.pathname.match(/^\/datasets\/([A-Za-z0-9_-]+)\/?$/) || [])[1] || '';
  function poll() {
    if (busy || document.hidden) return;
    busy = true;
    fetch(feed + (onSearch ? (feed.indexOf('?') === -1 ? '?' : '&') + 'on=' + encodeURIComponent(onSearch) : ''),
      { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) { if (d) apply(d); }, function () {})
      .then(function () { busy = false; });
  }
  // Each tick: the words first (no request), then the poll.
  function tick() { if (!document.hidden) refreshTimes(); poll(); }
  function schedule() { clearInterval(timer); timer = setInterval(tick, EVERY); }
  // A decision taken on this page (Proceed, Go ahead, Cancel, Stop, Finish here, Retry, Start over):
  // the bell says it was handled at once, not at the next poll.
  document.addEventListener('htmx:afterRequest', function (e) {
    var d = e.detail || {}, path = (d.pathInfo && d.pathInfo.requestPath) || (d.requestConfig && d.requestConfig.path) || '';
    if (d.successful && /^\/datasets\/[^/]+\/(search\/|start-over)/.test(path)) setTimeout(poll, 0);
  });
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { refreshTimes(); poll(); schedule(); } });
  schedule();
  window.sjNotifyPoll = poll;   // lets a page ask for a check right away
  if (location.hash === '#notifications' && btn) setTimeout(function () { btn.click(); }, 0);
})();

// ---- combobox (.sj-combo), delegated so it works after HTMX swaps ----
(function () {
  'use strict';
  function field(c) { return c.querySelector('.sj-combo__field'); }
  function opts(c) { return Array.prototype.slice.call(c.querySelectorAll('.sj-combo__opt')); }
  function clearActive(c) { opts(c).forEach(function (o) { o.classList.remove('sj-combo__opt--active'); }); }
  function visible(c) { return opts(c).filter(function (o) { return !o.hidden; }); }
  function filter(c) {
    var q = (field(c).value || '').toLowerCase();
    opts(c).forEach(function (o) { o.hidden = q !== '' && o.getAttribute('data-val').toLowerCase().indexOf(q) === -1; });
    var empty = c.querySelector('.sj-combo__empty');
    if (empty) empty.hidden = visible(c).length > 0;
  }
  function open(c) {
    document.querySelectorAll('.sj-combo.sj-open').forEach(function (o) { if (o !== c) close(o); });
    c.classList.add('sj-open'); field(c).setAttribute('aria-expanded', 'true');
    // Opening shows the full list; typing filters it.
    opts(c).forEach(function (o) { o.hidden = false; });
    var empty = c.querySelector('.sj-combo__empty'); if (empty) empty.hidden = true;
  }
  function close(c) { c.classList.remove('sj-open'); clearActive(c); var f = field(c); if (f) f.setAttribute('aria-expanded', 'false'); }

  document.addEventListener('focusin', function (e) {
    var f = e.target.closest && e.target.closest('.sj-combo__field'); if (f) open(f.closest('.sj-combo'));
  });
  document.addEventListener('input', function (e) {
    var f = e.target.closest && e.target.closest('.sj-combo__field'); if (!f) return;
    var c = f.closest('.sj-combo'); if (!c.classList.contains('sj-open')) open(c); filter(c);
  });
  document.addEventListener('click', function (e) {
    var chev = e.target.closest && e.target.closest('.sj-combo__chev');
    if (chev) { e.preventDefault(); var c = chev.closest('.sj-combo'); if (c.classList.contains('sj-open')) { close(c); } else { field(c).focus(); open(c); } return; }
    var opt = e.target.closest && e.target.closest('.sj-combo__opt');
    if (opt) { var c2 = opt.closest('.sj-combo'); field(c2).value = opt.getAttribute('data-val'); close(c2); field(c2).focus(); return; }
    if (!(e.target.closest && e.target.closest('.sj-combo'))) document.querySelectorAll('.sj-combo.sj-open').forEach(close);
  });
  document.addEventListener('keydown', function (e) {
    var f = e.target.closest && e.target.closest('.sj-combo__field'); if (!f) return;
    var c = f.closest('.sj-combo');
    if (e.key === 'Escape') { close(c); return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault(); if (!c.classList.contains('sj-open')) open(c);
      var vis = visible(c); if (!vis.length) return;
      var idx = vis.findIndex(function (o) { return o.classList.contains('sj-combo__opt--active'); });
      clearActive(c);
      idx = e.key === 'ArrowDown' ? (idx + 1) % vis.length : (idx <= 0 ? vis.length - 1 : idx - 1);
      vis[idx].classList.add('sj-combo__opt--active'); vis[idx].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter') {
      var act = c.querySelector('.sj-combo__opt--active');
      if (act && c.classList.contains('sj-open')) { e.preventDefault(); f.value = act.getAttribute('data-val'); close(c); }
    }
  });
})();

// A page that opens on an error from the action that led here (?err=) puts the focus on it, so
// a keyboard or screen reader user lands on what went wrong.
(function () {
  var f = document.querySelector('[data-focus-on-load]');
  if (f && f.focus) f.focus({ preventScroll: false });
})();

// Clock times in the reader's own time zone (LocalTime::tag): the server writes each as
// <time datetime="...Z" data-local="hm|hms|dhm"> with the UTC time as its text; this says it in the browser's
// zone wherever it lands (first paint, htmx swaps, lines a script adds), so a page never mixes the
// server's clock with the reader's. dhm says the day too ("23 Nov 2026, 09:17", the day the reader's).
// A line's copy text (data-copy) that starts with the time says it too.
(function () {
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function one(t) {
    if (t.hasAttribute('data-local-done')) return;
    var d = new Date(t.getAttribute('datetime') || '');
    if (isNaN(d)) return;
    var kind = t.getAttribute('data-local');
    var said = pad(d.getHours()) + ':' + pad(d.getMinutes()) + (kind === 'hms' ? ':' + pad(d.getSeconds()) : '');
    if (kind === 'dhm') said = d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() + ', ' + said;
    var was = t.textContent;
    t.setAttribute('data-local-done', '');
    if (was === said) return;
    t.textContent = said;
    var line = t.closest('[data-copy]');
    var copy = line ? line.getAttribute('data-copy') || '' : '';
    if (was !== '' && copy.indexOf(was) === 0) line.setAttribute('data-copy', said + copy.slice(was.length));
  }
  function all(root) { root.querySelectorAll('time[data-local]:not([data-local-done])').forEach(one); }
  all(document);
  new MutationObserver(function (records) {
    records.forEach(function (r) {
      r.addedNodes.forEach(function (n) {
        if (n.nodeType !== 1) return;
        if (n.matches('time[data-local]')) one(n); else all(n);
      });
    });
  }).observe(document.documentElement, { childList: true, subtree: true });
})();

// ---- a step still going: its time goes on beside it ----
// An element with data-since (the status line, a run's live line in the command center and in the Log: a step the pass
// said it started, StepStarted) says how long it has been going, " · 24 s", each second, until the next line replaces it.
(function () {
  'use strict';
  // The server's clock, not this device's: the page says the server's time as it drew it (body[data-now]), and the stream's
  // lines say it again (sjServerNow); the time going is counted from the step's start on that clock.
  var offset = 0;
  function serverNow(iso) { var t = Date.parse(iso || ''); if (!isNaN(t)) offset = t - Date.now(); }
  serverNow(document.body ? document.body.getAttribute('data-now') : '');
  function said(sec) { sec = Math.max(0, Math.floor(sec)); return sec < 60 ? sec + ' s' : Math.floor(sec / 60) + ' min ' + (sec % 60) + ' s'; }
  function tick() {
    var now = Date.now() + offset;
    document.querySelectorAll('[data-since]').forEach(function (el) {
      var at = Date.parse(el.getAttribute('data-since') || '');
      if (isNaN(at)) return;
      var box = el.querySelector(':scope > .lmsg') || el;
      var s = box.querySelector(':scope > .since');
      if (!s) { s = document.createElement('span'); s.className = 'since'; box.appendChild(s); }
      s.textContent = ' · ' + said((now - at) / 1000);
    });
  }
  window.sjSince = tick;
  window.sjServerNow = serverNow;
  setInterval(tick, 1000);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', tick); else tick();
})();
