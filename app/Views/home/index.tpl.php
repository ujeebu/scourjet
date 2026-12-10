<?php
/**
 * Home, the search page (both editions), in the home page's design (the mocks of 2026-12-07,
 * a new account, a returning one, a request typed): the one line "What list do you need?", then the request box on the mist band: the box, the Columns
 * pill (a tag input that opens under the request), the limits as pills (rows, credits to ask past where credits apply,
 * the time to stop after) and the orange Start, then the examples. Before any search the examples are cards (their
 * kind and their request, as typed) and Your searches is a designed empty state; after one, the examples are a row of
 * chips and Your searches lists the latest six (state, rows, what each spent with the money under it, when it last
 * changed; a running one refreshes itself) and links to the Searches page. Typing a request and pressing Start (or Enter)
 * posts to /searches: questions first, then the plan card. Styles: sj.css (the request look, the search page).
 *
 * Available: $examples (kind, title, sub, prompt, template), $recent (SearchListing rows, each with what it spent), $total
 * (how many searches the workspace has), $error, $slots (SlotNotice: under the box, how many searches can run at once and
 * how many more can start now).
 */
$examples = $examples ?? [];
$recent   = $recent ?? [];
$total    = (int) ($total ?? count($recent));
$error    = $error ?? '';
$prompt   = $prompt ?? '';   // what was typed, back after a refused start
// A limit the person lifted ('none': the field emptied) comes back empty, its pill saying "no limit".
// Shown with their thousands separators ("1,000"): the server reads the digits (SearchesController::create).
$maxRows  = ($maxRows ?? null) === 'none' ? '' : number_format((int) ($maxRows ?? 0) ?: 500);
$askCredits = ($askCredits ?? null) === 'none' ? '' : number_format((int) ($askCredits ?? 0) ?: 1000);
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
$fresh = $recent === [];   // no search yet: the examples as cards, and Your searches empty
$plus = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M8 3.5v9M3.5 8h9"/></svg>';
$arrow = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 8h10M9 4l4 4-4 4"/></svg>';
?>
<div class="wl sx" data-screen="home">
<div class="wl-in">
  <section class="sx-hero" aria-labelledby="sx-title">
    <h1 id="sx-title">What list do you need?</h1>
  </section>

  <form method="post" action="/searches" id="composerForm" class="sx-now">
    <div class="wl-comp sx-comp">
      <?php if ($error !== ''): ?><p class="msg err" role="alert"><?= $error /* string vars arrive HTML-escaped from the view layer: escaped again, an apostrophe showed as &#039; */ ?></p><?php endif ?>
      <?php if (is_array($refusal)): ?><p class="msg err refused" role="alert" id="go-refused"><span><?= $h($refusal['text']) ?></span> <span class="links"><a href="/policy" target="_blank" rel="noopener"><?= $h(\App\Lib\Harvester\Policy\RefusalCopy::READ_POLICY_LINK) ?></a><?php if ($refusal['review'] !== ''): ?> <a href="<?= $h($refusal['review']) ?>" target="_blank" rel="noopener"><?= $h(\App\Lib\Harvester\Policy\RefusalCopy::ASK_REVIEW_LINK) ?></a><?php endif ?></span></p><?php endif ?>
      <?php if ($blocked !== null): ?><p class="msg warn act" role="alert" id="go-why"><span><?= $h($blocked['text']) ?></span> <a class="btn ghost sm" href="<?= $h($blocked['href']) ?>"><?= $h($blocked['link']) ?></a></p><?php endif ?>
      <label class="sr-only" for="prompt">What do you want to find?</label>
      <textarea id="prompt" name="prompt" rows="3" required placeholder="<?= $h($examples[0]['prompt'] ?? 'Describe what you want to find') ?>"<?= is_array($refusal) ? ' data-refused="1" aria-describedby="go-refused"' : '' ?>><?= $h($prompt) ?></textarea>
      <input type="hidden" name="template_hint" id="templateHint" value="">
      <div class="sx-cols" id="colBox" role="group" aria-label="Columns" hidden>
        <input type="text" id="colInput" maxlength="80" aria-label="Add a column" placeholder="Add a column, then Enter" dir="auto" autocomplete="off">
      </div>
      <div class="sx-bar">
        <button type="button" class="sx-opt" id="colToggle" aria-expanded="false" aria-controls="colBox" title="Name the columns you want, in order. The first says what each row is."><?= $plus ?>Columns</button>
        <?php /* Rows and credits may have no limit: the field emptied, its pill says so ("Rows no limit"); time always has one. */ ?>
        <label class="sx-opt lim" title="Empty for no limit"><span class="lim-on">Up to</span><span class="lim-off">Rows</span> <input class="n" type="text" inputmode="numeric" name="limits[max_rows]" value="<?= $maxRows ?>" placeholder="no limit" size="5" style="width: <?= (strlen((string) $maxRows) ?: 7) + .6 ?>ch" aria-label="Maximum rows, empty for no limit"> <span class="lim-on">rows</span></label>
        <?php if ($creditsApply ?? true): /* self-hosted on providers that bill in their own units: no credit to ask past */ ?>
        <label class="sx-opt lim" title="Empty for no limit"><span class="lim-on">Ask me past</span><span class="lim-off">Credits</span> <input class="n" type="text" inputmode="numeric" name="limits[ask_credits]" value="<?= $askCredits ?>" placeholder="no limit" size="5" style="width: <?= (strlen((string) $askCredits) ?: 7) + .6 ?>ch" aria-label="Ask me past this many credits, empty for no limit"> <span class="lim-on">credits</span></label>
        <?php endif ?>
        <label class="sx-opt">Stop after <input class="n t" type="text" name="limits[stop_after]" value="<?= $h($stopAfter) ?>" size="7" maxlength="24" placeholder="20 min" autocomplete="off" aria-label="Stop after, a time from 1 minute to 72 hours"<?= !empty($timeRefused) ? ' aria-invalid="true"' : '' ?>></label>
        <span class="grow"></span>
        <?php if ($blocked !== null): ?><span class="hint go-why">No search can start now</span><?php endif ?>
        <button class="btn primary sx-go" type="submit" id="go" data-busy="Starting…" disabled<?= $blocked !== null ? ' data-blocked="1" aria-describedby="go-why"' : ($slots !== null ? ' aria-describedby="slots-line"' : '') ?>>Start <?= $arrow ?></button>
      </div>
    </div>
    <?php if ($slots !== null && $blocked === null): ?><p class="slots<?= $slots['busy'] ? ' busy' : '' ?>" id="slots-line"><?= $h($slots['text']) ?></p><?php endif ?>

    <?php if (!$fresh): ?>
    <div class="wl-ideas sx-ideas" role="group" aria-label="Examples">
      <?php foreach ($examples as $ex): ?>
      <button class="wl-idea" type="button" data-ex="<?= $h($ex['prompt']) ?>" data-template="<?= $h($ex['template']) ?>"><?= $plus . $h($ex['title']) ?></button>
      <?php endforeach ?>
    </div>
    <?php else: ?>
    <div class="sx-ex">
      <h2 class="sx-ex-h">Start from an example</h2>
      <div class="sx-tries" role="group" aria-label="Examples">
        <?php foreach ($examples as $ex): ?>
        <button class="sx-try" type="button" data-ex="<?= $h($ex['prompt']) ?>" data-template="<?= $h($ex['template']) ?>"><?php if (($ex['kind'] ?? '') !== ''): ?><span class="sx-try-k"><?= $h($ex['kind']) ?></span><?php endif ?><span class="sx-try-say"><?= $h($ex['prompt']) ?></span><span class="sx-plus" aria-hidden="true"><?= $plus ?></span></button>
        <?php endforeach ?>
      </div>
    </div>
    <?php endif ?>
  </form>

  <section class="sx-list" aria-labelledby="sx-list-h">
    <h2 id="sx-list-h">Your searches</h2>
    <?php if (!$fresh): ?>
    <div class="sx-card">
      <div class="sx-th" aria-hidden="true"><span>search</span><span>status</span><span class="r">rows</span><span class="sx-c-spent">spent</span><span class="r">updated</span><span></span></div>
      <div class="sx-rows">
        <?php foreach ($recent as $s) { include dirname(__DIR__) . '/searches/_home_row.tpl.php'; } ?>
      </div>
      <div class="sx-foot"><span><?php if ($total > count($recent)): ?><b><?= count($recent) ?></b> of <?= number_format($total) ?><?php endif ?></span><a class="btn ghost sm" href="/searches">All searches</a></div>
    </div>
    <?php else: ?>
    <div class="sx-empty">
      <div class="sx-empty-rows" aria-hidden="true">
        <span><i class="w2"></i><i class="pill"></i><i></i><i></i><i></i></span>
        <span><i class="w3"></i><i class="pill"></i><i></i><i></i><i></i></span>
      </div>
      <p><b>No searches yet</b><?php if (\App\Lib\Account\Edition::isHosted()): ?><a class="wl-link" href="/examples">See finished examples</a><?php endif ?></p>
    </div>
    <?php endif ?>
  </section>
</div>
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
    // An empty limit is kept empty: no limit.
    if (typeof d.r === 'string') form.elements['limits[max_rows]'].value = d.r;
    if (typeof d.c === 'string' && form.elements['limits[ask_credits]']) form.elements['limits[ask_credits]'].value = d.c;
    // The time limit as it was typed (st; the server reads it: a time it cannot read is refused, with the request kept). A
    // draft from before it was typed (t, in seconds) leaves the one shown.
    if (typeof d.st === 'string' && d.st.trim()) time.value = d.st.slice(0, 24);
    if (Array.isArray(d.cols)) { cols = d.cols.slice(0, 30); drawCols(); if (cols.length) showCols(true); }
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
  // Columns: the Columns pill opens a tag input under the request. Enter adds one, a chip drags to reorder, the x removes it;
  // the first says what each row is (its star).
  var colBox = document.getElementById('colBox'), colInput = document.getElementById('colInput'), colToggle = document.getElementById('colToggle');
  var cols = <?= json_encode(array_values($columns), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>, dragFrom = -1;
  refusedCols = JSON.stringify(cols);   // the columns sent with the refused request
  function showCols(open) { colBox.hidden = !open; colToggle.setAttribute('aria-expanded', open ? 'true' : 'false'); }
  colToggle.addEventListener('click', function () { var open = colBox.hidden; showCols(open); if (open) colInput.focus(); });
  function drawCols() {
    colBox.querySelectorAll('.sx-chip, input[type=hidden]').forEach(function (n) { n.remove(); });
    cols.forEach(function (name, i) {
      var chip = document.createElement('span'); chip.className = 'sx-chip'; chip.draggable = true; chip.title = i === 0 ? 'What each row is: ' + name : name;
      if (i === 0) { var star = document.createElement('i'); star.setAttribute('aria-hidden', 'true'); star.textContent = '★'; chip.appendChild(star); }
      var t = document.createElement('span'); t.dir = 'auto'; t.textContent = name;
      var x = document.createElement('button'); x.type = 'button'; x.setAttribute('aria-label', 'Remove ' + name); x.textContent = '×';
      x.addEventListener('click', function () { cols.splice(i, 1); drawCols(); colInput.focus(); });
      chip.addEventListener('dragstart', function (e) { dragFrom = i; e.dataTransfer.effectAllowed = 'move'; try { e.dataTransfer.setData('text/plain', name); } catch (err) {} });
      chip.addEventListener('dragover', function (e) { if (dragFrom >= 0) e.preventDefault(); });
      chip.addEventListener('drop', function (e) {
        e.preventDefault();
        if (dragFrom < 0 || dragFrom === i) return;
        cols.splice(i, 0, cols.splice(dragFrom, 1)[0]); dragFrom = -1; drawCols();
      });
      chip.addEventListener('dragend', function () { dragFrom = -1; });
      chip.appendChild(t); chip.appendChild(x); colBox.insertBefore(chip, colInput);
      var h = document.createElement('input'); h.type = 'hidden'; h.name = 'columns[]'; h.value = name; colBox.appendChild(h);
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
  // A limit's pill fits what is typed in it, measured (a digit or a letter is narrower than a ch), within 2 and 10 ch.
  form.querySelectorAll('.sx-opt input.n').forEach(function (i) {
    function size() {
      // Empty (no limit): sized to its "no limit".
      var v = i.value;
      if (v === '' && i.placeholder) i.value = i.placeholder;
      i.style.width = '2ch';
      var min = i.offsetWidth, max = min * 5;
      i.style.width = '0';
      i.style.width = Math.min(Math.max(i.scrollWidth + 2, min), max) + 'px';
      i.value = v;
    }
    i.addEventListener('input', size); size();
  });
  // A search that starts takes its draft with it (the operator, Nov 23: the last request stayed in the box after it ran):
  // the draft is kept only until Start, and a page the browser brings back from its history after a start opens empty.
  // A start the server refuses comes back with its words from the server, and they are a draft again.
  var started = false;
  form.addEventListener('submit', function () { started = true; try { sessionStorage.removeItem(KEY); } catch (e) {} });
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted || !started) return;
    started = false;
    form.reset();
    cols = []; drawCols(); showCols(false);
    sync();
  });
  if (cols.length) { drawCols(); showCols(true); }
  restore();
  sync();
})();
</script>
