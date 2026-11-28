// "Delete note" in the command center's feed (_cc_note_delete): once the server has answered a deletion, the feed is drawn
// again from the server (sj:feed-stale, cc.js), so the note's chip says "Deleted" and its button goes, everywhere the note is;
// keyboard focus, whose button is gone, goes to the line that says what the deletion did (data-cc-reply), as soon as the
// answer is in the feed and again once the feed is drawn again. One job, no globals: an ES module.
const feed = document.getElementById('cc-feed');
let pending = false;

function focusSaid() {
  const said = [...feed.querySelectorAll('[data-cc-reply="note_deleted"]')].pop();
  if (!said) return;
  said.setAttribute('tabindex', '-1');
  said.focus();
}

if (feed) {
  document.addEventListener('htmx:afterRequest', (e) => {
    const form = e.detail && e.detail.elt;
    if (!form || !form.matches || !form.matches('form[data-note-delete]') || !e.detail.successful) return;
    pending = true;
    focusSaid();
    document.dispatchEvent(new CustomEvent('sj:feed-stale'));
  });
  document.addEventListener('sj:feed-refresh', () => {
    if (!pending) return;
    pending = false;
    focusSaid();
  });
}
