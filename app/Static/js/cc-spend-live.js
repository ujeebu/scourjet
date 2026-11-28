// The run going on now says what it has spent so far in its own block, live (spec item 1). Each state frame of the
// stream puts back #cc-spend, which names that run and its figure (data-live-run, data-live-text: SpendSummary::view);
// after it (sj:state, workbook.js), the figure goes into the run's block in the command center's feed
// (#cc-run-{id} [data-cc-run-spend]). The feed rendered again (sj:feed-refresh, cc.js) may have been drawn before the
// newest frame: the block takes the newest figure again. Nothing while no run goes on, or while the feed has no block
// for it yet (the feed comes again with one, cc.js). One job, no globals: an ES module listening on the document.
function follow() {
  const spend = document.getElementById('cc-spend');
  const run = spend ? spend.getAttribute('data-live-run') : '';
  if (!run) return;
  const text = spend.getAttribute('data-live-text') || '';
  const block = document.getElementById('cc-run-' + run);
  const figure = block ? block.querySelector('[data-cc-run-spend]') : null;
  if (figure && text !== '' && figure.textContent !== text) figure.textContent = text;
}

document.addEventListener('sj:state', follow);
document.addEventListener('sj:feed-refresh', follow);
