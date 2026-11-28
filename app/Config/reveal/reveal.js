/*
 * Page reveal: clicks the controls a page hides public values behind ("view phone", "read more",
 * "load more", tabs and accordions) and keeps what they reveal. Run in the rendered page (a
 * scrape's custom_js), once the page has loaded.
 *
 * This file is static and reviewed. What to click comes as data only: the engine puts one JSON
 * object in place of the CONFIG marker below (a recipe and the phrase lists); nothing in it is
 * ever run as code. Selectors are only handed to querySelectorAll, text patterns are only
 * compared as words.
 *
 * What it does, in order:
 *  1. Captures responses first: wraps fetch and XMLHttpRequest before any click, keeping the
 *     same-origin JSON responses that match capture_glob (at most 10, 64 KB each).
 *  2. Picks the controls: the recipe's (selector / role / text pattern), else the visible,
 *     enabled controls whose accessible name, text or data-* attributes match a phrase of the
 *     wanted kinds.
 *  3. Never clicks: anything inside a form or a cookie-consent banner or dialog (whatever the
 *     recipe or the kinds), a link that leaves the page (another site, another
 *     page, a new window, a tel: or mailto: target), a control whose label is on the deny list or
 *     carries surcharge wording, and a control that would send something on the site's behalf:
 *     one whose dialog or modal (outside one, its parent or grandparent block) holds a text, tel
 *     or email input or a textarea, or whose label holds a request word ("get", "request",
 *     "demander", "anfragen"...) once the reveal phrase it matched is set aside, unless it is a
 *     plain disclosure (aria-expanded, aria-controls, a summary, a collapse, tab or modal toggle).
 *     This holds whatever opened the dialog, a recipe's click included. Stops at a CAPTCHA, login
 *     or paywall barrier. Hidden content is never forced visible: only what a visitor can click
 *     is clicked. Form submits and pop-up windows are blocked while it runs.
 *  4. Clicks and waits for a change: up to max_clicks clicks in all (a hard cap, in every mode),
 *     each control once (a load-more button again while it loads more), each waiting for wait_for (or any
 *     DOM change, or a captured response) for at most 5 s; 20 s for the whole phase.
 *  5. Writes its results into the page: <script type="application/json" id="sj-reveal"
 *     data-state="running|done"> holding {log, captured, flags, clicks, ms, others}, so the page
 *     HTML carries them to the reader. The page's <html> gets data-sj-reveal="done" at the end.
 *  6. Describes the controls it considered, for the training log (Training\ControlRecords): each
 *     log entry's control gets `f` (tag, role, label parts, data-* names, link kind, position,
 *     nearby text; digits masked, no addresses), and `others` lists the controls it left (at most
 *     60 described in all).
 *
 * It returns a Promise of the same results, for a runner that waits on the script's value.
 */
(function () {
  'use strict';

  var CONFIG = /*SJ_REVEAL_CONFIG*/{};

  var recipe = CONFIG.recipe || {};
  var vocab = CONFIG.vocab || {};
  var limits = CONFIG.limits || {};
  var PER_CLICK_MS = limits.per_click_ms || 5000;
  var TOTAL_MS = limits.total_ms || 20000;
  var SETTLE_MS = limits.settle_ms || 300;
  var CAPTURE_MAX = limits.capture_max || 10;
  var CAPTURE_CHARS = limits.capture_chars || 65536;
  var MAX_CLICKS = Math.max(1, Math.min(12, recipe.max_clicks || 8));
  var KINDS = recipe.kinds && recipe.kinds.length ? recipe.kinds : ['contact'];
  // The marker carries the run's nonce: a page's own (forged) results are never read.
  var MARKER_ID = 'sj-reveal' + (/^[a-f0-9]{8,64}$/.test(String(CONFIG.nonce || '')) ? '-' + CONFIG.nonce : '');
  /** Keys whose values are secrets: masked in what is captured. */
  var SECRET_KEY = /token|auth|session|csrf|xsrf|secret|passw|signature|apikey|api_key|(^|[_-])key($|[_-])/i;
  var CLICKABLE = 'button, a, summary, input[type="button"], input[type="submit"], [role="button"], [role="tab"], [role="link"], '
    + '[role="menuitem"], [onclick], [aria-expanded="false"]';
  var BARRIER_WIDGETS = 'iframe[src*="captcha"], iframe[src*="challenge"], iframe[title*="captcha" i], .g-recaptcha, .h-captcha, .cf-turnstile';

  var started = Date.now();
  var log = [];
  var captured = [];
  var flags = { barrier: null, possible_premium_relay: false };
  var clicks = 0;
  var marker = null;
  var others = [];

  function now() { return Date.now() - started; }

  // ---- words (folded as RevealVocabulary::fold folds them) ----
  function fold(s) {
    return String(s || '').normalize('NFD').replace(/\p{Mn}+/gu, '').toLowerCase().replace(/[^\p{L}\p{N}€£$]+/gu, ' ').trim();
  }
  function firstIn(text, phrases) {
    var t = ' ' + fold(text) + ' ';
    for (var i = 0; phrases && i < phrases.length; i++) {
      if (phrases[i] && t.indexOf(' ' + phrases[i] + ' ') >= 0) return phrases[i];
    }
    return null;
  }
  /** The kind a label reveals and the phrase it matched: {kind, phrase}, or null. */
  function kindOf(label) {
    var order = ['load_more', 'contact', 'expand'];
    for (var i = 0; i < order.length; i++) {
      var p = KINDS.indexOf(order[i]) >= 0 ? firstIn(label, (vocab.kinds || {})[order[i]]) : null;
      if (p) return { kind: order[i], phrase: p };
    }
    return null;
  }

  // ---- results in the page ----
  var aborted = false;
  /**
   * Writes the results into the marker. The marker is created once: when a click removed it
   * (the page was replaced or left), the run is over and nothing is written again, so the page
   * that comes back carries no results and is never read as the row's.
   */
  function write(state) {
    if (aborted) return null;
    if (marker && !marker.isConnected) {
      aborted = true;
      return null;
    }
    try {
      if (!marker) {
        marker = document.createElement('script');
        marker.type = 'application/json';
        marker.id = MARKER_ID;
        (document.body || document.documentElement).appendChild(marker);
      }
      var out = { v: 1, state: state, log: log, captured: captured, flags: flags, clicks: clicks, ms: now(), others: others };
      // "<" escaped: the JSON can never close its script element.
      marker.textContent = JSON.stringify(out).replace(/</g, '\\u003c');
      marker.setAttribute('data-state', state);
      if (state === 'done') document.documentElement.setAttribute('data-sj-reveal', 'done');
      return out;
    } catch (e) {
      return null;
    }
  }

  // ---- 1. response capture ----
  var globRe = null;
  var globOnPath = false;
  if (recipe.capture_glob) {
    var g = String(recipe.capture_glob).replace(/\*+/g, '*');
    globOnPath = g.charAt(0) === '/';
    globRe = new RegExp('^' + g.replace(/[.+?^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*') + '$');
  }
  /** Same scheme, host and port as the page. */
  function sameOrigin(u) {
    return u.protocol === location.protocol && u.host === location.host;
  }
  function wantedUrl(url) {
    var u;
    try { u = new URL(url, location.href); } catch (e) { return null; }
    if (!sameOrigin(u)) return null;
    if (globRe && !globRe.test(globOnPath ? u.pathname + u.search : u.href)) return null;
    return u.href;
  }
  /** A JSON value with every secret-named key's value masked. */
  function redact(v, depth) {
    if (depth > 20 || v === null || typeof v !== 'object') return v;
    if (Array.isArray(v)) return v.map(function (x) { return redact(x, depth + 1); });
    var out = {};
    Object.keys(v).forEach(function (k) { out[k] = SECRET_KEY.test(k) ? '[redacted]' : redact(v[k], depth + 1); });
    return out;
  }
  /** Raw text with every "secret-named key": value masked. */
  function redactText(t) {
    return t.replace(/("([^"\\]{1,80})"\s*:\s*)("(?:[^"\\]|\\.)*"|[^,}\]\s]+)/g, function (m, head, key) {
      return SECRET_KEY.test(key) ? head + '"[redacted]"' : m;
    });
  }
  function keep(url, status, text, type) {
    if (captured.length >= CAPTURE_MAX) return;
    var href = wantedUrl(url);
    if (href === null) return;
    text = String(text == null ? '' : text);
    var head = text.replace(/^\s+/, '').charAt(0);
    if (!/json/i.test(type || '') && head !== '{' && head !== '[') return;
    // The address without its query (signatures, tokens) or fragment.
    var u = new URL(href);
    var entry = { url: u.protocol + '//' + u.host + u.pathname, status: status };
    if (text.length > CAPTURE_CHARS) {
      entry.truncated = true;
      entry.text = redactText(text.slice(0, CAPTURE_CHARS));
    } else {
      try { entry.json = redact(JSON.parse(text), 0); } catch (e) { entry.text = redactText(text); }
    }
    captured.push(entry);
  }
  function installCapture() {
    var origFetch = window.fetch;
    if (typeof origFetch === 'function') {
      window.fetch = function (input) {
        var p = origFetch.apply(this, arguments);
        try {
          var url = typeof input === 'string' ? input : (input && input.url) || '';
          p.then(function (r) {
            try {
              var type = (r.headers && r.headers.get('content-type')) || '';
              if (wantedUrl(r.url || url) === null) return;
              r.clone().text().then(function (t) { keep(r.url || url, r.status, t, type); }, function () {});
            } catch (e) { /* a response we cannot read is not kept */ }
          }, function () {});
        } catch (e) { /* never break the page's own call */ }
        return p;
      };
    }
    var X = window.XMLHttpRequest && window.XMLHttpRequest.prototype;
    if (X) {
      var open = X.open;
      var send = X.send;
      X.open = function (method, url) { this.__sjUrl = url; return open.apply(this, arguments); };
      X.send = function () {
        var x = this;
        try {
          x.addEventListener('load', function () {
            try {
              var rt = x.responseType;
              if (rt && rt !== 'text' && rt !== 'json') return;
              var t = rt === 'json' ? JSON.stringify(x.response) : x.responseText;
              keep(x.responseURL || x.__sjUrl, x.status, t, rt === 'json' ? 'application/json' : x.getResponseHeader('content-type'));
            } catch (e) { /* as above */ }
          });
        } catch (e) { /* as above */ }
        return send.apply(this, arguments);
      };
    }
  }

  // ---- safety nets while it runs: no form is submitted (by a click or a script), no window opened ----
  function installGuards() {
    window.addEventListener('submit', function (e) { e.preventDefault(); e.stopImmediatePropagation(); }, true);
    try {
      HTMLFormElement.prototype.submit = function () { return undefined; };
      HTMLFormElement.prototype.requestSubmit = function () { return undefined; };
    } catch (e) { /* read-only */ }
    try { window.open = function () { return null; }; } catch (e) { /* read-only */ }
  }

  // ---- 2. controls ----
  function visible(el) {
    if (!el || !el.isConnected || el.closest('[hidden], [inert], [aria-hidden="true"]')) return false;
    var r = el.getBoundingClientRect();
    if (r.width <= 0 || r.height <= 0) return false;
    // Placed off the document (left: -9999px and the like): no visitor sees it.
    if (r.right + window.scrollX <= 0 || r.bottom + window.scrollY <= 0) return false;
    for (var n = el; n && n.nodeType === 1; n = n.parentElement) {
      var s = getComputedStyle(n);
      if (s.display === 'none' || s.visibility === 'hidden' || s.opacity === '0') return false;
    }
    return true;
  }
  function enabled(el) {
    return !el.disabled && el.getAttribute('aria-disabled') !== 'true';
  }
  function roleOf(el) {
    var r = (el.getAttribute('role') || '').toLowerCase();
    if (r) return r;
    var tag = el.tagName.toLowerCase();
    if (tag === 'button' || tag === 'summary' || (tag === 'input' && /^(button|submit|reset)$/i.test(el.type))) return 'button';
    if (tag === 'a' && el.hasAttribute('href')) return 'link';
    return '';
  }
  function cleanParts(parts) {
    var seen = {};
    return parts.map(function (p) { return String(p == null ? '' : p).replace(/\s+/g, ' ').trim(); }).filter(function (p) {
      if (!p || seen[p]) return false;
      seen[p] = true;
      return true;
    });
  }
  /** What an open shadow root renders as text (a custom element's face). */
  function shadowText(el) {
    if (!el.shadowRoot) return '';
    return Array.prototype.map.call(el.shadowRoot.children, function (c) { return c.innerText || c.textContent || ''; }).join(' ');
  }
  /** Every part a visitor reads a control by, whole: accessible name, labelledby text, title, text (an open shadow root's too), value. */
  function readParts(el) {
    var parts = [el.getAttribute('aria-label'), el.getAttribute('title')];
    var by = el.getAttribute('aria-labelledby');
    if (by) {
      by.split(/\s+/).forEach(function (id) { var n = document.getElementById(id); if (n) parts.push(n.textContent); });
    }
    parts.push(el.innerText || el.textContent, shadowText(el), el.value);
    return cleanParts(parts);
  }
  /** The control's data-* attribute names and values. */
  function dataParts(el) {
    var parts = [];
    for (var i = 0; i < el.attributes.length; i++) {
      var a = el.attributes[i];
      if (a.name.toLowerCase().indexOf('data-') === 0) parts.push(a.name.slice(5).replace(/[-_]+/g, ' '), a.value);
    }
    return cleanParts(parts);
  }
  /** Every part a control is known by: what a visitor reads, and its data-* names and values. */
  function labelParts(el) {
    return readParts(el).concat(dataParts(el));
  }
  /** The label shown in the log (name, title, text, value; cut). */
  function label(el) {
    var parts = [el.getAttribute('aria-label'), el.getAttribute('title')];
    var by = el.getAttribute('aria-labelledby');
    if (by) {
      by.split(/\s+/).forEach(function (id) { var n = document.getElementById(id); if (n) parts.push(n.textContent); });
    }
    parts.push(el.innerText || el.textContent, shadowText(el), el.value);
    var seen = {};
    return parts.filter(function (p) {
      p = String(p || '').replace(/\s+/g, ' ').trim();
      if (!p || seen[p]) return false;
      seen[p] = true;
      return true;
    }).map(function (p) { return String(p).replace(/\s+/g, ' ').trim(); }).join(' ').slice(0, 120);
  }
  /** A data-* attribute named with a contact word (data-phone, data-show-email...). */
  function contactData(el) {
    var words = vocab.data_attributes || [];
    for (var i = 0; i < el.attributes.length; i++) {
      var name = el.attributes[i].name.toLowerCase();
      if (name.indexOf('data-') !== 0) continue;
      var parts = name.slice(5).split(/[-_]/);
      for (var j = 0; j < parts.length; j++) if (words.indexOf(parts[j]) >= 0) return true;
    }
    return false;
  }
  function path(el) {
    var parts = [];
    for (var n = el, i = 0; n && n.nodeType === 1 && i < 3 && n !== document.body; n = n.parentElement, i++) {
      var p = n.tagName.toLowerCase();
      if (n.id && /^[A-Za-z][\w-]*$/.test(n.id) && !/\d{3,}/.test(n.id)) { parts.unshift(p + '#' + n.id); break; }
      var cls = String(n.getAttribute('class') || '').split(/\s+/).filter(function (c) { return /^[A-Za-z][\w-]*$/.test(c); }).slice(0, 2);
      parts.unshift(p + (cls.length ? '.' + cls.join('.') : ''));
    }
    return parts.join(' > ');
  }
  /** The roots to look into: the document and every open shadow root in it, nested ones too. */
  function roots() {
    var out = [document];
    for (var i = 0; i < out.length && i < 200; i++) {
      Array.prototype.forEach.call(out[i].querySelectorAll('*'), function (el) { if (el.shadowRoot) out.push(el.shadowRoot); });
    }
    return out;
  }
  function query(selector) {
    var out = [];
    try {
      roots().forEach(function (r) { Array.prototype.push.apply(out, r.querySelectorAll(selector)); });
    } catch (e) { return []; }
    return out;
  }
  /** A custom element whose face its page cannot read (a closed shadow root): its label cannot be checked. */
  function closedShadow(el) {
    if (el.tagName.indexOf('-') < 0 || el.shadowRoot) return false;
    var light = (el.textContent || '').replace(/\s+/g, ' ').trim();
    var shown = (el.innerText || '').replace(/\s+/g, ' ').trim();
    return light === '' || shown !== light;
  }
  /** In a form, or owned by one (a form attribute), across slots and shadow roots. */
  function inForm(el) {
    if (el.form) return true;
    for (var n = el, i = 0; n && i < 100; i++) {
      if (n.nodeType === 1 && n.tagName === 'FORM') return true;
      n = n.assignedSlot || n.parentElement || (n.getRootNode && n.getRootNode().host) || null;
    }
    return false;
  }
  /** A consent banner's id or class: a consent platform's name or word in it (consent_containers). */
  function consentNamed(n) {
    var names = (String(n.id || '') + ' ' + String(n.getAttribute('class') || '')).toLowerCase();
    var list = vocab.consent_containers || [];
    for (var i = 0; i < list.length; i++) {
      if (list[i] && names.indexOf(list[i]) >= 0) return true;
    }
    return false;
  }
  /** A box over the page: a dialog, or fixed or sticky. */
  function overlay(n) {
    var role = String(n.getAttribute('role') || '').toLowerCase();
    if (role === 'dialog' || role === 'alertdialog' || n.getAttribute('aria-modal') === 'true' || n.tagName === 'DIALOG') return true;
    var pos = '';
    try { pos = getComputedStyle(n).position; } catch (e) { /* not rendered */ }
    return pos === 'fixed' || pos === 'sticky';
  }
  /**
   * Inside a cookie-consent banner or dialog: an ancestor (or the control) named as one, or a
   * dialog or fixed/sticky box whose text holds a consent word. Never clicked, in any mode.
   */
  function inConsent(el) {
    for (var n = el, i = 0; n && i < 100; i++) {
      if (n.nodeType === 1 && n !== document.body && n !== document.documentElement) {
        if (consentNamed(n)) return true;
        if (overlay(n) && firstIn(String(n.innerText || n.textContent || '').slice(0, 4000), vocab.consent)) return true;
      }
      n = n.assignedSlot || n.parentElement || (n.getRootNode && n.getRootNode().host) || null;
    }
    return false;
  }
  // ---- controls that would send something on the site's behalf ----
  /** The fields a visitor types into: a control by one sends what is typed. */
  var TEXT_FIELDS = 'textarea, input:not([type]), input[type="text" i], input[type="tel" i], input[type="email" i]';
  /** Elements never taken for a control's own block: a whole landmark holds many blocks. */
  var LANDMARKS = { HTML: 1, BODY: 1, MAIN: 1, HEADER: 1, FOOTER: 1, NAV: 1, ASIDE: 1 };
  /** A dialog or modal: by its role, aria-modal, <dialog>, or a class named modal, dialog or popup. */
  function dialogLike(n) {
    var role = String(n.getAttribute('role') || '').toLowerCase();
    if (role === 'dialog' || role === 'alertdialog' || n.getAttribute('aria-modal') === 'true' || n.tagName === 'DIALOG') return true;
    return / (modal|dialog|popup) /.test(' ' + String(n.getAttribute('class') || '').toLowerCase().replace(/\s+/g, ' ') + ' ');
  }
  /** The control's block: its outermost dialog or modal, else its grandparent (or parent), never a landmark. */
  function blockOf(el) {
    var dialog = null;
    for (var n = el.parentElement, i = 0; n && i < 100 && n !== document.body && n !== document.documentElement; i++, n = n.parentElement) {
      if (dialogLike(n)) dialog = n;
    }
    if (dialog) return dialog;
    var block = null;
    for (var m = el.parentElement, k = 0; m && k < 2 && !LANDMARKS[m.tagName]; k++, m = m.parentElement) block = m;
    return block;
  }
  /** True when the control's block holds a field a visitor types into (shown or not). */
  function byTextField(el) {
    var b = blockOf(el);
    try { return !!b && b.querySelector(TEXT_FIELDS) !== null; } catch (e) { return true; }
  }
  /** A plain disclosure: it only shows or hides something (aria-expanded, aria-controls, a summary, a collapse, tab or modal toggle). */
  function disclosure(el) {
    if (el.tagName === 'SUMMARY' || el.hasAttribute('aria-expanded') || el.hasAttribute('aria-controls')) return true;
    var t = String(el.getAttribute('data-toggle') || el.getAttribute('data-bs-toggle') || '').toLowerCase();
    return t === 'collapse' || t === 'tab' || t === 'pill' || t === 'modal' || t === 'dropdown';
  }
  /** Every kind's reveal phrases, longest first: set aside from a label before its request words are looked for. */
  var REVEAL_PHRASES = (function () {
    var all = [];
    var kinds = vocab.all_kinds || vocab.kinds || {};
    Object.keys(kinds).forEach(function (k) { all = all.concat(kinds[k] || []); });
    return all.filter(Boolean).sort(function (a, b) { return b.length - a.length; });
  })();
  /** The request word a part of what a visitor reads holds once every reveal phrase in it is set aside, or null. */
  function requestWord(el) {
    var parts = readParts(el);
    for (var i = 0; i < parts.length; i++) {
      var t = ' ' + fold(parts[i]) + ' ';
      for (var j = 0; j < REVEAL_PHRASES.length; j++) {
        var p = ' ' + REVEAL_PHRASES[j] + ' ';
        while (t.indexOf(p) >= 0) t = t.replace(p, ' ');
      }
      var w = firstIn(t, vocab.request);
      if (w) return w;
    }
    return null;
  }

  /** The controls to click now, in page order: {el, label, kind, spec}. */
  function candidates() {
    var out = [];
    var specs = recipe.click || [];
    if (specs.length) {
      specs.forEach(function (spec, i) {
        query(spec.selector || CLICKABLE).forEach(function (el) {
          // An element with no role of its own (a link without href) is taken for any role named.
          if (spec.role && roleOf(el) && roleOf(el) !== spec.role) return;
          var l = label(el);
          var whole = labelParts(el).join(' ');
          if (spec.text_pattern && !firstIn(whole, [fold(spec.text_pattern)])) return;
          var k = kindOf(whole);
          // Without a text pattern a recipe's control must still read as a reveal: a phrase or a
          // contact data attribute (a selector alone may name any control).
          var matched = !!spec.text_pattern || !!k || (KINDS.indexOf('contact') >= 0 && contactData(el));
          out.push({ el: el, label: l, kind: k ? k.kind : KINDS[0], phrase: spec.text_pattern ? fold(spec.text_pattern) : (k ? k.phrase : null),
            spec: i, unmatched: !matched });
        });
      });
    } else {
      query(CLICKABLE).forEach(function (el) {
        var l = label(el);
        var k = kindOf(l);
        if (!k && KINDS.indexOf('contact') >= 0 && contactData(el)) k = { kind: 'contact', phrase: null };
        if (k) out.push({ el: el, label: l, kind: k.kind, phrase: k.phrase, spec: null });
      });
    }
    // A control nested in another one is one control.
    return out.filter(function (c, i) {
      for (var j = 0; j < out.length; j++) {
        if (j !== i && out[j].el !== c.el && out[j].el.contains(c.el)) return false;
      }
      return out.findIndex(function (o) { return o.el === c.el; }) === i;
    });
  }

  // ---- 3. what is never clicked ----
  function unsafe(c) {
    var el = c.el;
    if (c.unmatched) return 'unmatched';
    if (closedShadow(el)) return 'closed_shadow';
    if (inForm(el)) return 'in_form';
    if (inConsent(el)) return 'consent';
    // Each part the control is known by, whole (a deny word may sit past the shown label); its
    // data-* attributes against the deny words that hold there (not call: data-type="call" tags
    // many a contact control).
    var read = readParts(el);
    for (var i = 0; i < read.length; i++) {
      if (firstIn(read[i], vocab.deny)) return 'denied';
    }
    var data = dataParts(el);
    for (var d = 0; d < data.length; d++) {
      if (firstIn(data[d], vocab.deny_data || vocab.deny)) return 'denied';
    }
    var parts = read.concat(data);
    for (var j = 0; j < parts.length; j++) {
      if (firstIn(parts[j], vocab.surcharge)) return 'priced';
    }
    var a = el.closest('a[href]');
    if (a) {
      // Where the link really goes: its resolved address (a <base> counts).
      var proto = String(a.protocol || '').toLowerCase();
      if (proto === 'tel:' || proto === 'mailto:' || proto === 'sms:') return 'target_visible';
      // A javascript: link runs whatever it says: never clicked.
      if (proto === 'javascript:') return 'javascript';
      if (a.hasAttribute('download')) return 'download';
      var u;
      try { u = new URL(a.href); } catch (e) { return 'navigates'; }
      if (!sameOrigin(u)) return 'offsite';
      if (u.pathname !== location.pathname || u.search !== location.search) return 'navigates';
      if ((a.getAttribute('target') || '').toLowerCase() === '_blank') return 'new_window';
    }
    // Never a control that sends something on the site's behalf, whatever opened its dialog: one by
    // a field a visitor types into (the site is sent what is typed there, filled or not), or one
    // whose label asks for something, unless it only shows or hides something.
    if (byTextField(el)) return 'with_inputs';
    if (requestWord(el) && !disclosure(el)) return 'request';
    return null;
  }

  // ---- barriers: CAPTCHA, login, paywall ----
  /**
   * A barrier in root: a visible CAPTCHA widget, a visible password field, or barrier wording in
   * text. A page's own form (a review form with its CAPTCHA, a login box in a sidebar) is no
   * barrier until a click brings it up: $page leaves widgets inside forms and password fields
   * outside dialogs alone.
   */
  function barrierIn(root, text, page) {
    var widgets = (root.querySelectorAll ? Array.prototype.slice.call(root.querySelectorAll(BARRIER_WIDGETS)) : []);
    if (root.matches && root.matches(BARRIER_WIDGETS)) widgets.push(root);
    for (var i = 0; i < widgets.length; i++) {
      if (visible(widgets[i]) && !(page && widgets[i].closest('form'))) return 'captcha';
    }
    var pw = root.querySelectorAll ? root.querySelectorAll('input[type="password"]') : [];
    for (var j = 0; j < pw.length; j++) {
      if (visible(pw[j]) && !(page && !pw[j].closest('[role="dialog"], [aria-modal="true"], dialog'))) return 'login';
    }
    if (text && firstIn(text, vocab.barriers)) return 'barrier_text';
    return null;
  }
  /** A barrier the page shows as it stands: a CAPTCHA outside its forms, or a dialog asking to log in or prove a human. */
  function pageBarrier() {
    var b = barrierIn(document, '', true);
    if (b) return b;
    var dialogs = query('[role="dialog"], [aria-modal="true"], dialog[open]').filter(visible);
    for (var i = 0; i < dialogs.length; i++) {
      var d = barrierIn(dialogs[i], dialogs[i].innerText, false);
      if (d) return d;
    }
    return null;
  }

  // ---- 4. click and wait ----
  function textOf(node) {
    return node.nodeType === 3 ? node.nodeValue : node.nodeType === 1 ? (node.innerText || node.textContent || '') : '';
  }
  /**
   * Waits after a click: for wait_for when the recipe names it, else for a DOM change (then
   * SETTLE_MS more) or a captured response. Resolves {changed, added} with the elements added.
   */
  function waitChange(ms, captures) {
    return new Promise(function (resolve) {
      var added = [];
      var changed = false;
      var done = false;
      var timer = null;
      var obs = new MutationObserver(function (records) {
        records.forEach(function (rec) {
          if (marker && (rec.target === marker || marker.contains(rec.target))) return;
          changed = true;
          Array.prototype.forEach.call(rec.addedNodes || [], function (n) { if (n !== marker) added.push(n); });
          if (rec.type === 'attributes' && rec.target.nodeType === 1) added.push(rec.target);
        });
        if (changed && !recipe.wait_for && !timer) timer = setTimeout(finish, SETTLE_MS);
      });
      obs.observe(document.documentElement, { childList: true, subtree: true, characterData: true, attributes: true,
        attributeFilter: ['class', 'style', 'hidden', 'open', 'aria-expanded', 'aria-hidden'] });
      var poll = setInterval(function () {
        if (recipe.wait_for && query(recipe.wait_for).some(visible)) finish();
        else if (captured.length > captures && !timer) timer = setTimeout(finish, SETTLE_MS);
      }, 100);
      var limit = setTimeout(finish, ms);
      function finish() {
        if (done) return;
        done = true;
        obs.disconnect();
        clearInterval(poll);
        clearTimeout(limit);
        if (timer) clearTimeout(timer);
        var waited = recipe.wait_for ? query(recipe.wait_for).some(visible) : changed || captured.length > captures;
        resolve({ changed: waited, added: added });
      }
    });
  }
  /** The text around a control: its nearest ancestor with a little text (surcharge notes sit there). */
  function nearText(el) {
    for (var n = el.parentElement; n && n !== document.body; n = n.parentElement) {
      var t = n.innerText || '';
      if (t.length > 40) return t.slice(0, 600);
    }
    return '';
  }

  // ---- 6. what each considered control looked like, for the training log (no values) ----
  var FEATURES_MAX = 60;
  var described = 0;
  /** Free text with nothing personal: e-mail and web addresses replaced, every digit 0, cut to n. */
  function maskText(s, n) {
    return String(s == null ? '' : s).replace(/\s+/g, ' ').trim()
      .replace(/[^\s@<>()"',;:]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/gu, '[email]')
      .replace(/\b(?:[a-z][a-z0-9+.-]*:\/\/|www\.)\S+|\S+\.[a-z]{2,}\/\S*|\S*\?\S*=\S*/gi, '[url]')
      .replace(/\p{Nd}/gu, '0').slice(0, n);
  }
  /** Where a control's link goes, as a kind only: none, same-site, offsite, javascript, tel, mailto, fragment. */
  function hrefKind(el) {
    var a = el.closest('a[href]');
    if (!a) return 'none';
    if ((a.getAttribute('href') || '').trim().charAt(0) === '#') return 'fragment';
    var p = String(a.protocol || '').toLowerCase();
    if (p === 'javascript:') return 'javascript';
    if (p === 'tel:' || p === 'sms:') return 'tel';
    if (p === 'mailto:') return 'mailto';
    var u;
    try { u = new URL(a.href); } catch (e) { return 'none'; }
    if (!sameOrigin(u)) return 'offsite';
    return u.pathname === location.pathname && u.search === location.search ? 'fragment' : 'same-site';
  }
  /** The page region a control sits in: dialog, header, nav, footer, aside, main, or other. */
  function posOf(el) {
    for (var n = el; n && n.nodeType === 1; n = n.parentElement) {
      var t = n.tagName.toLowerCase();
      var r = (n.getAttribute('role') || '').toLowerCase();
      if (t === 'dialog' || r === 'dialog' || r === 'alertdialog' || n.getAttribute('aria-modal') === 'true') return 'dialog';
      if (t === 'nav' || r === 'navigation') return 'nav';
      if (t === 'aside' || r === 'complementary') return 'aside';
      if (t === 'main' || r === 'main' || t === 'article') return 'main';
      if (r === 'banner' || r === 'contentinfo') return r === 'banner' ? 'header' : 'footer';
      // A header or footer of a section or an article is part of it, not the page's.
      if ((t === 'header' || t === 'footer') && !(n.parentElement && n.parentElement.closest('article, aside, main, nav, section'))) return t;
    }
    return 'other';
  }
  function features(el) {
    try {
      var by = '';
      var ids = el.getAttribute('aria-labelledby');
      if (ids) by = ids.split(/\s+/).map(function (id) { var n = document.getElementById(id); return n ? n.textContent : ''; }).join(' ');
      var data = [];
      var dv = {};
      for (var i = 0; i < el.attributes.length && data.length < 10; i++) {
        var a = el.attributes[i];
        if (a.name.toLowerCase().indexOf('data-') !== 0) continue;
        var name = maskText(a.name.toLowerCase().slice(5), 40);
        data.push(name);
        // A value only when it is a short plain word (call, modal, true), never an id or a name.
        if (/^[a-z][a-z_-]{0,19}$/.test(a.value) && Object.keys(dv).length < 5) dv[name] = a.value;
      }
      var tag = el.tagName.toLowerCase();
      var own = tag === 'input' || tag === 'button';
      return { tag: tag, role: roleOf(el), type: own ? String(el.getAttribute('type') || '').toLowerCase().slice(0, 20) : '',
        aria: maskText(el.getAttribute('aria-label'), 200), by: maskText(by, 200), title: maskText(el.getAttribute('title'), 200),
        text: maskText((el.innerText || el.textContent || '') + ' ' + shadowText(el), 200), value: own ? maskText(el.value, 200) : '',
        data: data, dv: dv, href: hrefKind(el), pos: posOf(el), vis: visible(el), form: inForm(el),
        shadow: closedShadow(el) ? 'closed' : (el.shadowRoot || (el.getRootNode && el.getRootNode() !== document) ? 'open' : 'none'),
        near: maskText(nearText(el), 150) };
    } catch (e) {
      return null;
    }
  }
  /** Describes a control for a log entry (until FEATURES_MAX are described). */
  function describe(entry, el) {
    if (described >= FEATURES_MAX) return;
    var f = features(el);
    if (f) { entry.f = f; described++; }
  }
  /**
   * The controls the run left, described: its candidates not decided on (invisible, disabled, or
   * left at the end: max_clicks, timeout, barrier), then other clickable controls (unmatched),
   * visible ones first; up to FEATURES_MAX described in all.
   */
  function leftOver(end, decided) {
    var out = [];
    var seen = new Set();
    try {
      decided.forEach(function (el) { seen.add(el); });
      candidates().forEach(function (c) {
        if (seen.has(c.el) || described >= FEATURES_MAX) return;
        seen.add(c.el);
        var e = { reason: !visible(c.el) ? 'invisible' : !enabled(c.el) ? 'disabled' : end, kind: c.kind, path: path(c.el) };
        if (c.phrase) e.phrase = c.phrase;
        describe(e, c.el);
        out.push(e);
      });
      var hidden = [];
      var all = query(CLICKABLE).slice(0, 400);
      for (var i = 0; i < all.length && described < FEATURES_MAX; i++) {
        var el = all[i];
        if (seen.has(el)) continue;
        var inside = false;
        seen.forEach(function (s) { if (!inside && (s.contains(el) || el.contains(s))) inside = true; });
        if (inside) continue;
        if (!visible(el)) { hidden.push(el); continue; }
        var e = { reason: 'unmatched', path: path(el) };
        describe(e, el);
        out.push(e);
      }
      for (var j = 0; j < hidden.length && described < FEATURES_MAX; j++) {
        var h = { reason: 'unmatched', path: path(hidden[j]) };
        describe(h, hidden[j]);
        out.push(h);
      }
    } catch (e) { /* the description is a by-product: never break the run */ }
    return out;
  }

  async function run() {
    if (document.readyState === 'loading') {
      await new Promise(function (r) { document.addEventListener('DOMContentLoaded', r, { once: true }); });
    }
    installCapture();
    installGuards();
    write('running');
    var b = pageBarrier();
    if (b) {
      flags.barrier = b;
      log.push({ decision: 'stopped', reason: b });
      others = leftOver('barrier', []);
      return write('done');
    }
    var decided = new Set();
    var again = new Map();
    while (clicks < MAX_CLICKS && now() < TOTAL_MS) {
      var next = null;
      var list = candidates();
      for (var i = 0; i < list.length; i++) {
        var c = list[i];
        // A control not shown (yet: a dialog's second step) or disabled waits until it is.
        if (!visible(c.el) || !enabled(c.el)) continue;
        if (!decided.has(c.el) || (c.kind === 'load_more' && again.get(c.el))) { next = c; break; }
      }
      if (!next) break;
      var entry = { label: next.label, path: path(next.el), kind: next.kind };
      if (next.phrase) entry.phrase = next.phrase;
      if (next.spec !== null) entry.spec = next.spec;
      describe(entry, next.el);
      var why = unsafe(next);
      decided.add(next.el);
      if (why) {
        entry.decision = 'skipped';
        entry.reason = why;
        log.push(entry);
        continue;
      }
      var near = nearText(next.el);
      var captures = captured.length;
      try { next.el.scrollIntoView({ block: 'center' }); } catch (e) { /* not scrollable */ }
      clicks++;
      try {
        next.el.click();
      } catch (e) {
        entry.decision = 'skipped';
        entry.reason = 'click_failed';
        log.push(entry);
        continue;
      }
      var w = await waitChange(Math.max(0, Math.min(PER_CLICK_MS, TOTAL_MS - now())), captures);
      // The click replaced or left the page (the marker is gone): the run is over.
      if (!marker || !marker.isConnected) {
        aborted = true;
        return null;
      }
      entry.decision = 'clicked';
      entry.changed = w.changed;
      again.set(next.el, w.changed);
      var addedText = w.added.map(textOf).join(' ').slice(0, 4000);
      if (firstIn(near + ' ' + addedText, vocab.surcharge)) {
        entry.surcharge = true;
        // What the wording was found with: a number is flagged only when it is in there.
        entry.surcharge_text = (addedText + ' ' + near).replace(/\s+/g, ' ').trim().slice(0, 600);
        flags.possible_premium_relay = true;
      }
      var bar = null;
      for (var k = 0; k < w.added.length && !bar; k++) {
        if (w.added[k].nodeType === 1 && visible(w.added[k])) bar = barrierIn(w.added[k], textOf(w.added[k]), false);
      }
      bar = bar || pageBarrier();
      log.push(entry);
      if (bar) {
        flags.barrier = bar;
        log.push({ decision: 'stopped', reason: bar });
        break;
      }
      write('running');
    }
    others = leftOver(flags.barrier ? 'barrier' : clicks >= MAX_CLICKS ? 'max_clicks' : now() >= TOTAL_MS ? 'timeout' : 'not_reached', decided);
    return write('done');
  }

  return run().catch(function (e) {
    log.push({ decision: 'stopped', reason: 'script_error', error: String(e && e.message || e).slice(0, 200) });
    return write('done');
  });
})();
