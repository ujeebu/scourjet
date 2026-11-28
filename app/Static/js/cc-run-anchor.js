// The feed keeps its place when the spend strip above it changes height, and the run going on stays in sight (checkpoint
// A, review point 2), without taking the feed from its reader. The feed opens on its newest item (cc.js), but never past the
// heading of the run going on now: on open and when the feed is drawn again (sj:feed-refresh), a heading above the
// feed's top is brought back to it. When the strip changes height (a state frame puts it back with a line more or less:
// sj:state), a feed that was at its end stays at its end (a reply just sent stays in view), and a heading that was in
// view stays in view. Once the reader has moved the feed themselves (wheel, touch, a key in the feed, a press on it) or
// sent a message, the heading no longer moves it; nor does the keyboard opening or the composer growing (neither is the
// strip). One job, no globals: an ES module.
const feed = document.getElementById('cc-feed');
let reader = false;   // the reader moved the feed or sent a message: from now on their position is theirs
let inView = false;   // the running run's heading was in view at the feed's last position
let atEnd = false;    // the feed was at its end there
let stripHeight = -1;
let watched = null;

const live = () => feed.querySelector('.cc-run.live');
function headingIn(block) {
  const f = feed.getBoundingClientRect(), h = block.querySelector('.cc-run-h').getBoundingClientRect();
  return h.height > 0 && h.top >= f.top - 0.5 && h.bottom <= f.bottom + 0.5;
}
function note() {
  const b = live();
  inView = !!b && headingIn(b);
  atEnd = feed.scrollTop + feed.clientHeight >= feed.scrollHeight - 2;
}
// The running run's block back into view from above (the block whole from its top), or its heading from below.
function show() {
  const b = live();
  if (!b || reader) return;
  const f = feed.getBoundingClientRect(), top = b.getBoundingClientRect().top, h = b.querySelector('.cc-run-h').getBoundingClientRect();
  if (top < f.top) feed.scrollTop -= f.top - top;
  else if (h.bottom > f.bottom) feed.scrollTop += h.bottom - f.bottom;
  note();
}
function stripMoved(height) {
  if (stripHeight >= 0 && Math.abs(height - stripHeight) > 0.5) {
    const wasAtEnd = atEnd, wasInView = inView;
    if (wasAtEnd) feed.scrollTop = feed.scrollHeight;
    if (wasInView) show();
    note();
  }
  stripHeight = height;
}
const ro = 'ResizeObserver' in window ? new ResizeObserver(() => { if (watched && watched.isConnected) stripMoved(watched.getBoundingClientRect().height); }) : null;
// The strip is put back whole by each state frame and by an answer's regions: the new one is the one watched.
function watch() {
  const strip = document.getElementById('cc-spend');
  if (!ro || strip === watched) return;
  if (watched) ro.unobserve(watched);
  watched = strip;
  if (strip) ro.observe(strip);
}
const mine = () => { reader = true; };

if (feed) {
  show();
  note();
  watch();
  feed.addEventListener('scroll', note, { passive: true });
  for (const type of ['wheel', 'touchstart', 'pointerdown', 'keydown']) feed.addEventListener(type, mine, { passive: true });
  document.addEventListener('submit', e => { if (e.target && e.target.closest && e.target.closest('[data-composer]')) mine(); }, true);
  document.addEventListener('sj:feed-refresh', show);
  document.addEventListener('sj:state', watch);
  document.addEventListener('htmx:oobAfterSwap', watch);   // an answer puts the strip back out of band
}
