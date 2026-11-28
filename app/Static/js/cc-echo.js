// The person's words move from the prompt to the feed at once (spec item 18; operator, 2026-11-23: the prompt empties as
// soon as it is sent). While the prompt's post is on its way (#cmp-form, from its htmx:beforeSend), the prompt is empty
// and its words sit at the feed's end as a pending exchange, "Working on it" under them. The reply brings the words
// itself: the pending exchange goes just before it swaps in (htmx:beforeSwap of that request). A request that failed, or
// a reply that did not take the words (a refusal: no data-cmp-ok), gives them back to the prompt, unless the person
// typed something else meanwhile. The feed rendered again meanwhile (sj:feed-refresh, cc.js) drops the pending exchange:
// it goes back at the end. One job, no globals: an ES module listening on the document.
const form = document.getElementById('cmp-form');
const feed = document.getElementById('cc-feed');
let pending = null;   // { xhr, el }: the request on its way and its exchange
let sent = null;      // { xhr, words }: what the request on its way took from the prompt, given back if it fails

function exchange(words) {
  const x = document.createElement('div');
  x.className = 'cc-x cc-x--pending';
  x.setAttribute('data-cc-pending', '');
  const you = document.createElement('p');
  you.className = 'cc-you';
  you.dir = 'auto';
  const who = document.createElement('span');
  who.className = 'sr-only';
  who.textContent = 'You: ';
  you.append(who, words);
  const sys = document.createElement('p');
  sys.className = 'cc-sys';
  sys.setAttribute('role', 'status');
  const spin = document.createElement('span');
  spin.className = 'spin';
  spin.setAttribute('aria-hidden', 'true');
  const said = document.createElement('span');
  said.textContent = 'Working on it';
  sys.append(spin, said);
  x.append(you, sys);
  return x;
}

function show() {
  if (!pending) return;
  if (pending.el.parentNode !== feed || feed.lastElementChild !== pending.el) feed.appendChild(pending.el);
  feed.scrollTop = feed.scrollHeight;
}

function done(e) {
  if (!pending || (e.detail && e.detail.xhr) !== pending.xhr) return;
  pending.el.remove();
  pending = null;
}

// The prompt, emptied or refilled, sized again (cc.js grows it on input).
function setPrompt(text, value) {
  text.value = value;
  text.dispatchEvent(new Event('input', { bubbles: true }));
}

// The request ended: words a failed request or a refusal did not take go back to the prompt, if it is still empty.
function settle(e) {
  const d = e.detail || {};
  if (!sent || d.xhr !== sent.xhr) return;
  const words = sent.words;
  sent = null;
  const xs = feed.querySelectorAll('.cc-x');
  const last = xs.length ? xs[xs.length - 1] : null;
  const taken = d.successful && last && last.hasAttribute('data-cmp-ok');
  const text = form.elements.namedItem('text');
  if (!taken && text && String(text.value || '').trim() === '') setPrompt(text, words);
}

if (form && feed) {
  document.addEventListener('htmx:beforeSend', (e) => {
    const d = e.detail || {};
    if (d.elt !== form) return;
    const text = form.elements.namedItem('text');
    const words = text ? String(text.value || '').trim() : '';
    if (!words) return;
    if (pending) pending.el.remove();
    pending = { xhr: d.xhr, el: exchange(words) };
    sent = { xhr: d.xhr, words: text.value };
    setPrompt(text, '');
    show();
  });
  document.addEventListener('htmx:beforeSwap', done);
  document.addEventListener('htmx:afterRequest', (e) => { done(e); settle(e); });
  document.addEventListener('sj:feed-refresh', show);
}
