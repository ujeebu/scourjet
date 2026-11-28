// Keyboard focus stays on a proposal card after one of its answers (Apply, Skip, Apply all, Skip all: _proposal_card).
// The answer puts the card back (the state's regions, or a change card's exchange), so the button pressed is gone: focus
// goes to the same place on the card as it now stands, the next change's first action (the last change's when the
// answered one was last), else the card's title; nowhere when the card left. A change card read again (Read it again) is
// closed and its new reading follows it, marked as the card it renews (data-renews): focus goes to that card's title.
// - Only when focus was on the card as the answer was sent, or nowhere (the "Apply this change" dialog sends the card's
//   own form again as it closes; a pointer that focuses no button), so a pointer elsewhere keeps its place; and only
//   when, as the answer settles, focus is still nowhere or within the card's own exchange: what the person moved to
//   meanwhile (the composer, while a slow answer was asked) keeps the focus.
// - Only for that answer: one the server refused or never got (no swap follows it) leaves nothing behind for a later
//   swap to move focus with, and one the server answered with something else to ask first (HX-Retarget: that dialog,
//   whose script focuses it) leaves the focus there.
// - Never out of an open modal dialog (aria-modal): what is behind it is not the person's to reach.
// One job, no globals: an ES module.
let back = null;   // { card: the card's id, at: the answered change's place, -1 for the card's own actions, form: the answer's form }

const inDialog = (el) => !!(el && el.closest && el.closest('[aria-modal="true"]'));
const nowhere = () => !document.activeElement || document.activeElement === document.body;
// The card that renews a change card (its new reading), when the answer made one.
const renewal = (card) => {
  const pid = card.getAttribute('data-change');
  const next = pid ? document.querySelector('[data-proposal-card][data-renews="' + CSS.escape(pid) + '"]') : null;
  return next && !next.hidden ? next : null;
};
const focusTitle = (card) => {
  const title = card.querySelector('.cc-card-t');
  if (title) { title.setAttribute('tabindex', '-1'); title.focus(); }
};

document.addEventListener('submit', (e) => {
  const card = e.target.closest && e.target.closest('[data-proposal-card]');
  if (!card || !(card.contains(document.activeElement) || nowhere())) { back = null; return; }
  const item = e.target.closest('[data-proposal]');
  back = { card: card.id, at: item ? [...card.querySelectorAll('[data-proposal]')].indexOf(item) : -1, form: e.target };
}, true);

document.addEventListener('htmx:beforeSwap', (e) => {
  const d = e.detail;
  if (back && d && d.elt === back.form && d.xhr && d.xhr.getResponseHeader('HX-Retarget')) back = null;
});

document.addEventListener('htmx:afterRequest', (e) => {
  if (back && e.detail && e.detail.elt === back.form && !e.detail.successful) back = null;
});

document.addEventListener('htmx:afterSettle', () => {
  if (!back) return;
  const { card: id, at } = back;
  back = null;
  const card = document.getElementById(id);
  const a = document.activeElement;
  if (!card || card.hidden || card.contains(a) || inDialog(a)) return;
  if (!nowhere() && !(card.closest('.cc-x') || card).contains(a)) return;   // moved elsewhere meanwhile: it stays there
  const next = renewal(card);
  if (next) { focusTitle(next); return; }
  const items = card.querySelectorAll('[data-proposal]');
  const item = at >= 0 && items.length ? items[Math.min(at, items.length - 1)] : null;
  const action = item && item.querySelector('button, a[href]');
  if (action) { action.focus(); return; }
  focusTitle(card);
});
