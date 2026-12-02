<?php
/**
 * Home: the composer is the hero. The headline and a one-line lede stand centred over a wide New
 * search box (its own title kept for screen readers only: the headline says it); the examples are
 * chips under it, one sideways-scrolling row on a phone. There are no hero buttons: the box is the
 * start, and Your searches is listed below (All searches: the Searches page, also in the account menu). Typing a prompt and pressing Start (or
 * Enter) posts to /searches. Both editions.
 *
 * Available: $examples (title, sub, prompt, template), $recent (SearchListing rows, each with what it spent), $error, $slots
 * (SlotNotice: under the box, how many searches can run at once and how many more can start now).
 */
$examples = $examples ?? [];
$recent   = $recent ?? [];
$error    = $error ?? '';
$prompt   = $prompt ?? '';   // what was typed, back after a refused start
$maxRows  = (int) ($maxRows ?? 0) ?: 500;
$askCredits = (int) ($askCredits ?? 0) ?: 1000;
// The run's time limit ("Stop after", TimeLimit): typed in free form, from a minute to 72 hours; the default unless a refused
// start chose another, or what was typed when the time itself was refused.
$maxSeconds = (int) ($maxSeconds ?? 0);
$maxSeconds = $maxSeconds >= \App\Lib\Harvester\Domain\TimeLimit::MIN_SECONDS && $maxSeconds <= \App\Lib\Harvester\Domain\TimeLimit::MAX_SECONDS ? $maxSeconds : \App\Lib\Harvester\Domain\TimeLimit::DEFAULT_SECONDS;
$stopAfter = is_string($stopAfter ?? null) && trim($stopAfter) !== '' ? mb_substr(trim($stopAfter), 0, 24) : \App\Lib\Harvester\Domain\TimeLimit::said($maxSeconds);
$columns  = $columns ?? [];
$blocked  = $blocked ?? null;   // hosted: why no search can start now (StartNotice), with its link
$refusal  = $refusal ?? null;   // the usage policy refused the request in the box: why, and the links (HomeController::refusal)
$slots    = $slots ?? null;     // how many searches can run at once and how many more now (SlotNotice), null with no limit
if ($blocked !== null) { \App\Lib\Edition\Extensions::pages()->startNoticeShown(); }
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$updated = static function (string $iso): string {
    if ($iso === '') { return ''; }
    try { $d = (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC')); } catch (\Throwable) { return ''; }
    return 'Updated ' . ($d->format('Y-m-d') === gmdate('Y-m-d') ? $d->format('H:i') : $d->format('M j'));
};
$arrow = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4"/></svg>';
?>
<div class="view home" data-screen="home">
  <div class="hero">
    <h1>Describe the data. Get the dataset.</h1>
    <p class="lede">Say what you need from the public web and which columns. ScourJet returns rows, each value linked to the page it came from.</p>

    <form method="post" action="/searches" id="composerForm" class="hgrid">
      <div class="card composer">
        <div class="c-head sr-only"><h3>New search</h3><span>Enter to start</span></div>
        <?php if ($error !== ''): ?><p class="msg err" role="alert"><?= $error /* string vars arrive HTML-escaped from the view layer: escaped again, an apostrophe showed as &#039; */ ?></p><?php endif ?>
        <?php if (is_array($refusal)): ?><p class="msg err refused" role="alert" id="go-refused"><span><?= $h($refusal['text']) ?></span> <span class="links"><a href="/policy" target="_blank" rel="noopener"><?= $h(\App\Lib\Harvester\Policy\RefusalCopy::READ_POLICY_LINK) ?></a><?php if ($refusal['review'] !== ''): ?> <a href="<?= $h($refusal['review']) ?>" target="_blank" rel="noopener"><?= $h(\App\Lib\Harvester\Policy\RefusalCopy::ASK_REVIEW_LINK) ?></a><?php endif ?></span></p><?php endif ?>
        <?php if ($blocked !== null): ?><p class="msg warn act" role="alert" id="go-why"><span><?= $h($blocked['text']) ?></span> <a class="btn ghost sm" href="<?= $h($blocked['href']) ?>"><?= $h($blocked['link']) ?></a></p><?php endif ?>
        <div class="c-body">
          <label class="sr-only" for="prompt">What do you want to find?</label>
          <textarea id="prompt" name="prompt" rows="3" required placeholder="<?= $h($examples[0]['prompt'] ?? 'Describe what you want to find') ?>"<?= is_array($refusal) ? ' data-refused="1" aria-describedby="go-refused"' : '' ?>><?= $h($prompt) ?></textarea>
          <input type="hidden" name="template_hint" id="templateHint" value="">
          <svg class="illo" viewBox="0 0 200 130" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" aria-hidden="true">
            <path d="M30 92 120 62 176 82 86 112Z" class="pl"/>
            <path d="M30 92v8l56 20v-8M86 120l90-30v-8"/>
            <path d="M30 72 120 42 176 62 86 92Z" class="pl"/>
            <path d="M30 72v8l56 20M86 100l90-30v-8"/>
            <path d="M30 52 120 22 176 42 86 72Z" class="pl"/>
            <path d="M30 52v8l56 20v-8M86 80l90-30v-8"/>
            <path d="M44 52.5 124 26M58 57.5 138 31M72 62.5 152 36M86 67.5 166 41" stroke-width="1"/>
            <path d="M66 40 146 13.5 150 15 70 41.5Z" class="ink" stroke="none"/>
            <path d="M100 47 116 41.5M100 52 128 42.5" stroke-width="2.5" stroke-linecap="round"/>
          </svg>
        </div>
        <details class="columns" id="colBox">
          <summary>Columns (optional)</summary>
          <p class="hint">Name the columns you want, in order. The first says what each row is. ScourJet picks the types and may add more after yours.</p>
          <div class="tags-box" id="colTags"><input type="text" class="tags-input" id="colInput" maxlength="80" aria-label="Add a column" placeholder="Type a column name and press Enter" dir="auto" autocomplete="off"></div>
        </details>
        <div class="crow">
          <label class="limit">Up to <input class="n" type="text" inputmode="numeric" name="limits[max_rows]" value="<?= $maxRows ?>" size="5" aria-label="Maximum rows"> rows</label>
          <?php if ($creditsApply ?? true): /* self-hosted on providers that bill in their own units: no credit to ask past */ ?>
          <label class="limit">Ask me past <input class="n" type="text" inputmode="numeric" name="limits[ask_credits]" value="<?= $askCredits ?>" size="5" aria-label="Ask me past this many credits"> credits</label>
          <?php endif ?>
          <label class="limit">Stop after <input class="n t" type="text" name="limits[stop_after]" value="<?= $h($stopAfter) ?>" size="7" maxlength="24" placeholder="20 min" autocomplete="off" aria-label="Stop after, a time from 1 minute to 72 hours"<?= !empty($timeRefused) ? ' aria-invalid="true"' : '' ?>></label>
          <span class="grow"></span>
          <?php if ($blocked !== null): ?><span class="hint go-why">No search can start now</span><?php endif ?>
          <button class="btn primary" type="submit" id="go" data-busy="Starting…" disabled<?= $blocked !== null ? ' data-blocked="1" aria-describedby="go-why"' : ($slots !== null ? ' aria-describedby="slots-line"' : '') ?>>Start <?= $arrow ?></button>
        </div>
        <?php if ($slots !== null && $blocked === null): ?><p class="slots<?= $slots['busy'] ? ' busy' : '' ?>" id="slots-line"><?= $h($slots['text']) ?></p><?php endif ?>
      </div>
      <div class="stack" role="group" aria-label="Examples">
        <?php foreach ($examples as $ex): ?>
          <button class="idea" type="button" data-ex="<?= $h($ex['prompt']) ?>" data-template="<?= $h($ex['template']) ?>"><span class="t"><b><?= $h($ex['title']) ?></b><small><?= $h($ex['sub']) ?></small></span><span class="circ"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><path d="M8 3v10M3 8h10"/></svg></span></button>
        <?php endforeach ?>
      </div>
    </form>
  </div>

  <?php if ($recent !== []): ?>
    <div class="recent">
      <div class="recent-h"><h3>Your searches</h3><a class="textbtn" href="/searches">All searches</a></div>
      <div class="rlist">
        <?php foreach ($recent as $s): ?>
          <a href="/datasets/<?= $h(rawurlencode($s['id'])) ?>" data-search-id="<?= $h($s['id']) ?>"><span class="t"><b title="<?= $h($s['fullName'] ?? $s['name']) ?>"><?= $h($s['label'] ?? $s['name']) ?></b><small><span class="st <?= $h($s['pillClass']) ?>"><?= $h($s['pill']) ?></span><?php if ($s['step'] !== null): ?><span class="meta"><?= $h($s['step']['label']) ?></span><?php $step = $s['step']; include __DIR__ . '/../dataset/_plan_steps.tpl.php'; ?><?php endif ?><?php if ($s['schedule'] !== ''): ?><span class="meta"><?= $h($s['schedule']) ?></span><?php endif ?><?php if ($updated($s['activityAt']) !== ''): ?><span class="meta"><?= $h($updated($s['activityAt'])) ?></span><?php endif ?></small><?php if (($s['spend'] ?? '') !== ''): ?><small class="t-spend" data-search-spend><?= $h($s['spend']) ?></small><?php endif ?></span><span class="num n"><?= number_format($s['rows']) ?> rows</span><span class="circ sm"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 11 11 5M6 5h5v5"/></svg></span></a>
        <?php endforeach ?>
      </div>
    </div>
  <?php endif ?>
</div>
<script>
(function () {
  var form = document.getElementById('composerForm');
  var prompt = document.getElementById('prompt');
  var go = document.getElementById('go');
  var hint = document.getElementById('templateHint');
  // Hosted, an account that can't start a search: Start stays off, with the reason above it.
  var blocked = go.getAttribute('data-blocked') === '1';
  // A request the usage policy refused stays in the box: Start is off until the request or its columns change (a refused
  // column chip removed counts: the columns are checked with the request).
  var refusedText = prompt.getAttribute('data-refused') === '1' ? prompt.value : null, refusedCols = null;
  function asRefused() { return refusedText !== null && prompt.value === refusedText && JSON.stringify(cols) === refusedCols; }
  function sync() { go.disabled = blocked || !prompt.value.trim() || asRefused(); fit(); save(); }
  // The box grows with what is typed or filled in (an example, a draft), up to 40% of the screen;
  // past that it scrolls. Its CSS min-height is the floor.
  function fit() { prompt.style.height = 'auto'; prompt.style.height = Math.min(prompt.scrollHeight + 2, Math.round(window.innerHeight * 0.4)) + 'px'; }
  // The draft (prompt, limits, columns) is kept for this tab, so leaving to top up and coming back
  // finds it in place. Per-viewer convenience only: the server never relies on it.
  var KEY = 'sj-home-draft', time = form.elements['limits[stop_after]'];
  function save() {
    try { sessionStorage.setItem(KEY, JSON.stringify({ p: prompt.value, r: form.elements['limits[max_rows]'].value, c: (form.elements['limits[ask_credits]'] || {}).value, st: time.value, cols: cols })); } catch (e) {}
  }
  function restore() {
    if (prompt.value.trim()) return;
    var d = null;
    try { d = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (e) {}
    if (!d || !d.p) return;
    prompt.value = d.p;
    if (d.r) form.elements['limits[max_rows]'].value = d.r;
    if (d.c && form.elements['limits[ask_credits]']) form.elements['limits[ask_credits]'].value = d.c;
    // The time limit as it was typed (st; the server reads it: a time it cannot read is refused, with the request kept). A
    // draft from before it was typed (t, in seconds) leaves the one shown.
    if (typeof d.st === 'string' && d.st.trim()) time.value = d.st.slice(0, 24);
    if (Array.isArray(d.cols)) { cols = d.cols.slice(0, 30); drawCols(); }
  }
  prompt.addEventListener('input', function () { hint.value = hint.value && prompt.dataset.fromEx !== prompt.value ? '' : hint.value; sync(); });
  prompt.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
      e.preventDefault();
      if (!go.disabled) { form.requestSubmit(); }
    }
  });
  document.querySelectorAll('[data-ex]').forEach(function (b) {
    b.addEventListener('click', function () {
      prompt.value = b.getAttribute('data-ex');
      prompt.dataset.fromEx = prompt.value;
      hint.value = b.getAttribute('data-template') || '';
      sync(); prompt.focus();
    });
  });
  // Columns: a tag input. Enter adds one, a chip drags to reorder, the x removes it.
  var colInput = document.getElementById('colInput'), colTags = document.getElementById('colTags');
  var cols = <?= json_encode(array_values($columns), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>, dragFrom = -1;
  refusedCols = JSON.stringify(cols);   // the columns sent with the refused request
  function drawCols() {
    colTags.querySelectorAll('.chip, input[type=hidden]').forEach(function (n) { n.remove(); });
    cols.forEach(function (name, i) {
      var chip = document.createElement('span'); chip.className = 'chip'; chip.draggable = true; chip.title = i === 0 ? 'Identity column: ' + name : name;
      var t = document.createElement('span'); t.className = 'chip-t'; t.dir = 'auto'; t.textContent = (i === 0 ? '\u2605 ' : '') + name;
      var x = document.createElement('button'); x.type = 'button'; x.className = 'chip-x'; x.setAttribute('aria-label', 'Remove ' + name); x.textContent = '\u00d7';
      x.addEventListener('click', function () { cols.splice(i, 1); drawCols(); colInput.focus(); });
      chip.addEventListener('dragstart', function (e) { dragFrom = i; e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', name); } catch (err) {} });
      chip.addEventListener('dragover', function (e) { if (dragFrom >= 0) e.preventDefault(); });
      chip.addEventListener('drop', function (e) {
        e.preventDefault();
        if (dragFrom < 0 || dragFrom === i) return;
        cols.splice(i, 0, cols.splice(dragFrom, 1)[0]); dragFrom = -1; drawCols();
      });
      chip.addEventListener('dragend', function () { dragFrom = -1; });
      chip.appendChild(t); chip.appendChild(x); colTags.insertBefore(chip, colInput);
      var h = document.createElement('input'); h.type = 'hidden'; h.name = 'columns[]'; h.value = name; colTags.appendChild(h);
    });
    sync();   // a chip added or removed can turn Start back on after a refusal
  }
  function addCol() {
    var v = colInput.value.trim();
    colInput.value = '';
    if (v && cols.length < 30 && !cols.some(function (c) { return c.toLowerCase() === v.toLowerCase(); })) { cols.push(v); drawCols(); }
  }
  colInput.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); addCol(); }
    else if (e.key === 'Backspace' && colInput.value === '' && cols.length) { cols.pop(); drawCols(); }
  });
  colInput.addEventListener('blur', addCol);
  form.addEventListener('input', save);
  // A search that starts takes its draft with it (the operator, Nov 23: the last request stayed in the box after it ran):
  // the draft is kept only until Start, and a page the browser brings back from its history after a start opens empty.
  // A start the server refuses comes back with its words from the server, and they are a draft again.
  var started = false;
  form.addEventListener('submit', function () { started = true; try { sessionStorage.removeItem(KEY); } catch (e) {} });
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted || !started) return;
    started = false;
    form.reset();
    cols = []; drawCols();
    sync();
  });
  if (cols.length) { drawCols(); document.getElementById('colBox').open = true; }
  restore();
  sync();
})();
</script>
