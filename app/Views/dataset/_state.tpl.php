<?php
/**
 * The workbook's state regions, all from one Workbook::state() view model ($wb):
 *   toolbar  #wb-state  pill, row count and the confirmed among them, activity line, last update, elapsed
 *   ctl      #wb-ctl    the header Pause / Resume control
 *   strip    #wb-strip  decision strip (waiting), Done strip, or Stopped card
 *   cutn     #wb-cut-n  the row count on the Cut filter (wb-filters.js counts the rows on the page into it)
 *   zero     #wb-zero   the zero-results card that replaces the grid (_state/zero)
 *   marks    #wb-marks  under the toolbar, the person's latest mark and its Undo, or what marks are for (_state/marks)
 *   dupes    #wb-dupes  under it, the rows the look after the last pass found may be duplicates, with Review; hidden when none (_state/dupes)
 *   said     #wb-relearned, #wb-steering-said: the steering read again from the person's own marks, and what the reading of
 *            the marks left out, each with OK (dismissed for good). The rules the self-check adjusted ask for nothing: the run
 *            that uses them says so in its block in the feed (_cc_feed), and the plan card until it starts (AdjustedRules)
 *   ready    #wb-ready  the plan-ready card: what the search will do and cost, Proceed / Edit setup / Cancel
 *   leave    #wb-leave  "You can leave this page" while a search plans or runs, empty otherwise (_state/leave)
 *   notes    #wb-notes  "Your notes" above the composer in Details: each steering note with its status, and when the next one is used
 *   chips    #wb-chips  the command center's buttons for the state (spec 6.4), each the same form or view as its button
 *   ccpill   #cc-pill   the command center's status on its top line: "Needs you", "Run 2 · running", "Done"
 *   spend    #cc-spend  on that line, what the search spent: a short figure, its details in a popover (SpendSummary::view, _state/spend)
 *   steern   #wb-steer-n the count of notes waiting, on the Steer button
 *   proposals #wb-proposals "Suggested for run N" in the feed: the planner's changes after a run (change_cards or
 *            strategy_approval), each with Apply, Edit and Skip, all at once too; hidden while there is none (_state/proposals)
 *   suggest  #wb-suggest an engine v2 search's reconsideration suggestions in the feed (reconsider_cards), a card each with
 *            Accept and Reject, an accepted one with Undo until it applies; hidden while there is none (_state/suggest)
 *
 * The page includes it once per region ($region). The stream and the Task 8 HTMX actions
 * render $region = 'all': #wb-state first (the swap target), the rest marked hx-swap-oob so
 * HTMX and workbook.js put each region back in its place.
 *
 * Available: $wb (Workbook::state()), $region ('all' or one region's name above), $forceOob
 * (true: a region rendered alone is marked hx-swap-oob too, for an answer that puts it back beside its own message).
 */
$wb     = $wb ?? [];
$region = $region ?? 'all';
$all    = $region === 'all';
$oob    = $all || !empty($forceOob) ? ' hx-swap-oob="true"' : '';
$h      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id     = rawurlencode((string) $wb['datasetId']);
$status = (string) $wb['status'];
$mins   = static function (float $sec): string {
    if ($sec < 60) { return 'under a minute'; }
    return number_format((int) ceil($sec / 60)) . ' min';
};
// The elapsed time beside Pause: 4:12, or 1:04:12 past an hour (workbook.js ticks it each second).
$clockOf = static function (int $sec): string {
    $sec = max(0, $sec);
    return $sec >= 3600 ? sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60) : sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
};
// One POST form per action; HTMX swaps the returned state in place, plain POST gets a 302.
// While the server works the button says so (sj.js busy states: data-busy).
$busy = ['pause' => 'Pausing…', 'resume' => 'Resuming…', 'stop' => 'Stopping…', 'approve' => 'Starting…', 'finish' => 'Finishing…',
    'find-more' => 'Starting…', 'retry' => 'Retrying…', 'repeat-weekly' => 'Saving…'];
$action = static function (string $name, string $label, string $cls = 'btn') use ($id, $h, $busy): string {
    $url = '/datasets/' . $id . '/search/' . $name;
    return '<form class="inline" method="post" action="' . $h($url) . '" hx-post="' . $h($url) . '" hx-target="#wb-state" hx-swap="outerHTML">'
        . '<button class="' . $h($cls) . '" type="submit"' . (isset($busy[$name]) ? ' data-busy="' . $h($busy[$name]) . '"' : '') . '>' . $h($label) . '</button></form>';
};
// Small screens hide this one: the bottom dock already holds the Export menu beside the strip.
// A plain GET link: the browser downloads it natively (Content-Disposition: attachment), which
// mobile browsers do reliably; sj.js only adds the busy state and the "Downloaded" message.
$exportName = (string) ($wb['exportName'] ?? '');
$export = '<a class="btn primary strip-export" href="/datasets/' . $h($id) . '/export?format=csv" data-export-link'
    . ($exportName !== '' ? ' data-export-name="' . $h($exportName) . '.csv"' : '') . '>Export CSV</a>';
$cause = (string) $wb['cause'];
// "Find more · uses your 1 new note": the run it starts uses the notes waiting (Steering\SteeringNotes).
$waiting = (int) ($wb['notesWaiting'] ?? 0);
$findMore = 'Find more' . ($waiting > 0 ? ' · uses your ' . $waiting . ($waiting === 1 ? ' new note' : ' new notes') : '');
?>
<?php if ($all || $region === 'toolbar'): ?>
<div id="wb-state" class="wb-state"<?= $region === 'toolbar' && !empty($forceOob) ? ' hx-swap-oob="true"' : '' ?> data-status="<?= $h($status) ?>" data-plan-waits="<?= $status === 'waiting' && (($wb['ready'] ?? null) !== null || is_array($wb['pending']['question'] ?? null)) ? '1' : (($wb['look']['state'] ?? null) === \App\Lib\Harvester\Service\FirstLook::RUNNING ? 'look' : '0') ?>" data-pill="<?= $h($wb['pill']) ?>" data-active="<?= $wb['active'] ? '1' : '0' ?>" data-zero="<?= $wb['zero'] ? '1' : '0' ?>" data-count="<?= (int) $wb['count'] ?>" data-confirmed="<?= (int) ($wb['confirmed'] ?? $wb['count']) ?>" data-complete="<?= (int) $wb['complete'] ?>" data-complete-confirmed="<?= (int) ($wb['completeConfirmed'] ?? $wb['complete']) ?>" data-credits="<?= (int) $wb['credits'] ?>">
  <?php if (($wb['run'] ?? null) !== null): ?><span class="runno" id="wb-run">Run <?= (int) $wb['run'] ?></span> <?php endif ?><span class="st <?= $h($wb['pillClass']) ?>"><?= $h($wb['pill']) ?></span>
  <?php /* What the search spent is said once, in the command center (#cc-spend, region spend), never here. */ ?>
  <?php /* "33 rows · 8 confirmed", "12 rows · all confirmed": the rows in the table and the confirmed ones among them (RowConfirmation;
     workbook.js keeps both as rows come, the confirmed figure in data-n). */ $tbConf = (int) ($wb['confirmed'] ?? $wb['count']); ?>
  <span class="state"><span class="n" id="wb-count"><?= number_format((int) $wb['count']) ?></span> <span id="wb-count-noun"><?= (int) $wb['count'] === 1 ? 'row' : 'rows' ?></span><span id="wb-conf"<?= (int) $wb['count'] === 0 ? ' hidden' : '' ?>> · <span class="n" id="wb-confirmed" data-n="<?= $tbConf ?>"><?= $tbConf >= (int) $wb['count'] ? 'all' : number_format($tbConf) ?></span> confirmed</span> <span class="what" id="wb-activity">· <?= $h($wb['activity']) ?></span>
  <span class="when hide-sm"><span id="wb-updated"><?= $wb['updatedAt'] !== '' ? 'updated ' . \App\Lib\LocalTime::tag((string) ($wb['updatedTs'] ?? '')) : '' ?></span><?php if ($status === 'done' && (int) $wb['elapsed'] >= 60): ?> · took <?= $h($mins((float) $wb['elapsed'])) ?><?php endif ?></span></span>
  <?php if (($wb['step'] ?? null) !== null): $step = $wb['step']; include __DIR__ . '/_plan_steps.tpl.php'; endif ?>
</div>
<?php endif ?>
<?php if ($all || $region === 'ctl'):
  // Stop, beside Pause (or Resume): a danger outline, not filled (the page keeps one primary action),
  // with its confirm saying what it does (SearchCopy::stopConfirm). Same server action and checks as before.
  $stop = static function () use ($id, $h, $wb): string {
      $url = '/datasets/' . $id . '/search/stop';
      return '<form class="inline" method="post" action="' . $h($url) . '" hx-post="' . $h($url) . '" hx-target="#wb-state" hx-swap="outerHTML"'
          . ' data-confirm="' . $h(\App\Lib\Harvester\Service\SearchCopy::stopConfirm((int) $wb['count'], $wb['schedule'] ?? null)) . '"'
          . ' data-confirm-title="Stop this search?" data-confirm-ok="Stop" data-confirm-cancel="Keep running" data-confirm-variant="danger">'
          . '<button class="btn sm stop" type="submit" data-busy="Stopping…">Stop</button></form>';
  };
?>
<span id="wb-ctl" class="wb-ctl"<?= $oob ?>><?php
  // Pausing only stops a pass, and planning has none yet: while planning the control is Stop.
  if ($status === 'planning') { echo $stop(); }
  elseif ($status === 'running') {
    // How long it has been running, beside Pause: ticked each second on the page from the server's figure, no traffic.
    if ($wb['elapsedLive'] ?? false): ?><span class="elapsed n" id="wb-elapsed" data-elapsed="<?= (int) $wb['elapsed'] ?>" data-live="1" role="timer" aria-label="Running for <?= $h($mins((float) $wb['elapsed'])) ?>"><?= $h($clockOf((int) $wb['elapsed'])) ?></span><?php endif;
    echo $action('pause', 'Pause', 'btn ghost sm') . $stop();
  }
  elseif ($status === 'paused') { echo $action('resume', 'Resume', 'btn ghost sm') . $stop(); }
  // Start over is offered only when no pass runs or is planned (Workbook::startOver), with its confirm.
  $startOver = $wb['startOver'] ?? null;
  if ($startOver !== null):
?><details class="ctl-more"><summary class="btn ghost sm ic" aria-label="More search actions" title="More"><svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="8" r="1.4"/><circle cx="8" cy="8" r="1.4"/><circle cx="12.5" cy="8" r="1.4"/></svg></summary><div class="menu"><?php
    if ($startOver !== null): ?><form class="inline" method="post" action="/datasets/<?= $h($id) ?>/start-over" data-confirm="<?= $h($startOver) ?>" data-confirm-title="Start over" data-confirm-variant="danger" data-confirm-ok="Start over"><button class="mi" type="submit" data-busy="Starting over…">Start over</button></form><?php endif
  ?></div></details><?php endif ?></span>
<?php endif ?>
<?php if ($all || $region === 'strip'): ?>
<div id="wb-strip"<?= $oob ?>>
  <?php if ($status === 'waiting' && is_array($wb['pending']['question'] ?? null)):
    // The one question a search waits with before it runs (understand_first): answered on the plan card (in the command center's feed)
    // (its options, or the person's own words), where Proceed waits for it (spec 6.1, the plan card).
    $q = $wb['pending']['question'];
    // Several questions (the reading's own and those about its assumptions): answered together on the card.
    $nq = is_array($wb['pending']['questions'] ?? null) ? count($wb['pending']['questions']) : 1;
  ?>
    <div class="strip ask" role="region" aria-label="Needs your answer">
      <p class="ask-q"><b dir="auto"><?= $nq > 1 ? $h(([2 => 'Two', 3 => 'Three'][$nq] ?? (string) $nq) . ' questions before it plans.') : $h($q['text'] ?? '') ?></b> <span class="ask-note">Nothing has run yet.</span></p>
      <a class="btn ghost" href="#details=plan" data-details="plan"><?= $nq > 1 ? 'Answer the questions' : 'Answer the question' ?></a>
      <?= $action('stop', 'Stop', 'btn ghost') ?>
    </div>
  <?php elseif ($status === 'waiting' && ($wb['ready'] ?? null) !== null): /* the plan-ready card stands above the grid (region ready), not in the bottom bar */ ?>
  <?php elseif ($status === 'waiting' && is_array($wb['decision'] ?? null)): $d = $wb['decision']; ?>
    <?php /* The limit decision, in compact labelled lines with its sums (LimitDecision): the run's price, the limit, finishing. */ ?>
    <div class="strip decide" role="region" aria-label="Needs your decision">
      <div class="strip-what">
        <p class="strip-h"><b><?= $h($d['head']) ?></b></p>
        <dl class="strip-lines"><?php foreach ($d['lines'] as [$k, $v]): ?>
          <div><dt><?= $h($k) ?></dt> <dd><?= $h($v) ?></dd></div><?php endforeach ?>
        </dl>
        <?php if (($d['note'] ?? '') !== ''): ?><p class="strip-note"><?= $h($d['note']) ?></p><?php endif ?>
      </div>
      <?php /* One button, Go ahead; the other answers are text (Finish here, New limit). */ ?>
      <?= $action('finish', 'Finish here', 'textbtn') ?>
      <?php if (is_array($d['newLimit'] ?? null)): $nl = $d['newLimit']; $nlUrl = '/datasets/' . $id . '/search/approve'; ?>
      <?php /* A new credit limit, or none, so it stops asking at each run (LimitDecision::newLimit, SearchLoop::approve). */ ?>
      <details class="newlim">
        <summary class="textbtn">New limit</summary>
        <form class="newlim-f lf" novalidate method="post" action="<?= $h($nlUrl) ?>" hx-post="<?= $h($nlUrl) ?>" hx-target="#wb-state" hx-swap="outerHTML">
          <input type="hidden" name="new_limit" value="1">
          <span class="lrow">
            <label class="lrow-l" for="newlim-n">New credit limit</label>
            <span class="lrow-v"><input id="newlim-n" type="text" name="credits" value="<?= $h(number_format((int) $nl['offer'])) ?>" inputmode="numeric" autocomplete="off" data-min="<?= (int) $nl['min'] ?>" aria-label="New credit limit, above <?= $h(number_format((int) $nl['min'] - 1)) ?> spent"><small>credits</small></span>
            <label class="lim-none"><input type="checkbox" name="no_limit" value="1"> No limit</label>
          </span>
          <span class="newlim-acts">
            <button class="textbtn" type="button" data-newlim-cancel>Cancel</button>
            <button class="btn primary" type="submit" data-busy="Starting…">Go ahead</button>
          </span>
        </form>
      </details>
      <?php endif ?>
      <?= $action('approve', 'Go ahead', 'btn primary') ?>
    </div>
  <?php elseif ($status === 'done' && !$wb['legacy'] && !$wb['zero']): ?>
    <div class="strip done">
      <span><b><?= number_format((int) $wb['count']) ?> <?= (int) $wb['count'] === 1 ? 'row' : 'rows' ?></b> found, <?= (int) ($wb['confirmed'] ?? $wb['count']) < (int) $wb['count'] ? number_format((int) $wb['confirmed']) . ' confirmed, ' : '' ?><?= number_format((int) $wb['complete']) ?> complete<?= (string) ($wb['perRow'] ?? '') !== '' ? ', ' . $h($wb['perRow']) : '' ?>.<?= $cause !== '' ? ' ' . $h($cause) . '.' : '' ?><?php
        if (($wb['weakest'] ?? []) !== []):
          ?> Least filled: <?= implode(', ', array_map(static fn(array $f): string => $h($f['label']) . ' ' . (int) $f['pct'] . '%', $wb['weakest'])) ?>.<?php
        endif ?></span>
      <?php if ($wb['summary'] ?? false): ?><a class="btn ghost" href="#details=activity">See summary</a><?php endif ?>
      <?= $action('find-more', $findMore, 'btn ghost') ?>
      <?php if (($wb['slotsBusy'] ?? null) !== null): ?><span class="hint slots-busy"><?= $h($wb['slotsBusy']) ?></span><?php endif ?>
      <?php if ($wb['weekly']): ?><span class="hint">Repeats weekly</span><?php else: ?><?= $action('repeat-weekly', 'Repeat weekly', 'btn ghost') ?><?php endif ?>
      <?= $export ?>
    </div>
  <?php elseif ($status === 'stopped'):
    $reason = (string) ($wb['stopReason'] ?? '');
  ?>
    <div class="strip stop">
      <?php
        // Limits stopped it (amber: raise the limit and carry on); anything else failed (red).
        $limitStop = in_array($reason, ['out_of_credits', 'ai_cap', 'key_cap', 'account_blocked', 'llm_budget', 'monthly_cap', 'llm_budget_project', 'max_credits', 'max_time', 'max_passes', 'max_rows'], true);
        $kept = (int) $wb['count'];
      ?>
      <?php
        // What Retry's run is expected to take (RetryCost), as labelled lines: hosted out of credits, the balance and what
        // the next run needs; otherwise Retry's own estimate.
        $retryLines = is_array($wb['retry'] ?? null) ? \App\Lib\Harvester\Service\Spend\RetryCost::lines($wb['retry'], (int) ($wb['nextRun'] ?? 1), $reason === 'out_of_credits') : [];
      ?>
      <div class="strip-what"><p class="strip-h"><span class="msg bare <?= $limitStop ? 'warn' : 'err' ?>" role="alert"><?= $h($cause !== '' ? $cause : 'The search stopped before it finished') ?>.</span> <?= is_array($wb['replanFailed'] ?? null) ? $h(\App\Lib\Harvester\Service\ReplanSnapshot::RETRY) /* right after a re-plan: Retry plans again with the change */ : ($kept > 0 ? 'The ' . number_format($kept) . ($kept === 1 ? ' row' : ' rows') . ' found so far ' . ($kept === 1 ? 'is' : 'are') . ' kept.' : 'Nothing was lost.') . ($limitStop ? '' : ($cause === \App\Lib\Harvester\Service\SearchCopy::stopReason('worker_died') ? ' Retry continues from here.' : ' Retry tries again.')) ?></p>
      <?php if ($retryLines !== []): ?><dl class="strip-lines"><?php foreach ($retryLines as [$k, $v]): ?>
        <div><dt><?= $h($k) ?></dt> <dd><?= $h($v) ?></dd></div><?php endforeach ?>
      </dl><?php endif ?></div>
      <?php if ($reason === 'out_of_credits' && \App\Lib\Account\Edition::isHosted()): ?>
        <a class="btn primary" href="/account?topup=needed">Top up to continue</a>
      <?php elseif (in_array($reason, ['key_cap', 'account_blocked'], true) && \App\Lib\Account\Edition::isHosted()): ?>
        <a class="btn primary" href="/account?limit=<?= $h($reason) ?>">See Billing and usage</a>
      <?php elseif ($reason === 'out_of_credits'): ?>
        <a class="btn" href="/credits">Go to Credits</a>
      <?php elseif ($reason === 'llm_budget'): ?>
        <a class="btn ghost" href="/settings">Go to Settings</a>
      <?php elseif ($reason === 'monthly_cap' || $reason === 'llm_budget_project'): ?>
        <a class="btn ghost" href="#details=setup">Change limits</a>
      <?php endif ?>
      <?php /* Retry falls back to Resume, so a limit-stopped search can carry on once it's raised. */ ?>
      <?php $retryGhost = in_array($reason, ['out_of_credits', 'llm_budget', 'monthly_cap', 'llm_budget_project'], true)
          || (in_array($reason, ['key_cap', 'account_blocked'], true) && \App\Lib\Account\Edition::isHosted()); ?>
      <?= $action('retry', 'Retry', $retryGhost ? 'btn ghost' : 'btn primary') ?>
      <?php if (($wb['slotsBusy'] ?? null) !== null): ?><span class="hint slots-busy"><?= $h($wb['slotsBusy']) ?></span><?php endif ?>
    </div>
  <?php endif ?>
</div>
<?php endif ?>
<?php if ($all || $region === 'said'): ?>
<?php $okForm = static function (string $key, string $target) use ($id, $h): string {
    // OK: this notice is dismissed for good for this search (stored on the search, any device).
    $url = '/datasets/' . $id . '/notices/dismiss';
    return '<form class="inline" method="post" action="' . $h($url) . '" hx-post="' . $h($url) . '" hx-target="' . $h($target) . '" hx-swap="outerHTML">'
        . '<input type="hidden" name="key" value="' . $h($key) . '"><button class="btn ghost sm" type="submit" data-busy="Hiding…">OK</button></form>';
}; ?>
<?php $relearned = $wb['relearned'] ?? null; $startOverConfirm = $wb['startOver'] ?? null; ?>
<div id="wb-relearned" class="msg info act" role="status"<?= $oob ?><?= $relearned === null ? ' hidden' : '' ?>>
  <?php if ($relearned !== null): ?>
    <span><?= $h((string) $relearned['note']) ?></span>
    <span class="acts"><?php if ($startOverConfirm !== null): ?><form class="inline" method="post" action="/datasets/<?= $h($id) ?>/start-over" data-confirm="<?= $h($startOverConfirm) ?>" data-confirm-title="Start over" data-confirm-variant="danger" data-confirm-ok="Start over"><button class="btn ghost sm" type="submit" data-busy="Starting over…">Start over</button></form><?php endif ?><?= $okForm((string) $relearned['key'], '#wb-relearned') ?></span>
  <?php endif ?>
</div>
<?php $said = $wb['steeringSaid'] ?? null; ?>
<div id="wb-steering-said" class="msg info act" role="status"<?= $oob ?><?= $said === null || !empty($said['dismissed']) ? ' hidden' : '' ?>>
  <?php if ($said !== null && empty($said['dismissed'])): ?>
    <span dir="auto"><?= $h((string) $said['note']) ?></span>
    <span class="acts"><?= $okForm((string) $said['key'], '#wb-steering-said') ?></span>
  <?php endif ?>
</div>
<?php endif ?>
<?php if ($all || $region === 'cutn'): ?>
<span id="wb-cut-n" class="n" data-view-n="cut"<?= $oob ?>><?= number_format((int) ($wb['cut'] ?? 0)) ?></span>
<?php endif ?>
<?php if ($all || $region === 'zero'): (static function (array $wb, \Closure $h, string $oob, string $cause, \Closure $action, string $findMore): void { include __DIR__ . '/_state/zero.tpl.php'; })($wb, $h, $oob, $cause, $action, $findMore); endif ?>
<?php if ($all || $region === 'marks'): (static function (array $wb, \Closure $h, string $oob): void { include __DIR__ . '/_state/marks.tpl.php'; })($wb, $h, $oob); endif ?>
<?php if ($all || $region === 'dupes'): (static function (array $wb, \Closure $h, string $oob): void { include __DIR__ . '/_state/dupes.tpl.php'; })($wb, $h, $oob); endif ?>
<?php if ($all || $region === 'ready'):
  // The plan-ready line above the grid: the plan waits for its OK, what the first run is expected to take, and the plan
  // card in Details, where each line changes and Proceed is (spec 6.1, the plan card: the view keeps one orange action).
  $r = $wb['ready'] ?? null;
?>
<section id="wb-ready" class="card ready-card ready-line"<?= $oob ?><?= $r === null ? ' hidden' : '' ?> aria-labelledby="wb-ready-title">
  <?php if ($r !== null): ?>
  <div class="ready-head">
    <h2 id="wb-ready-title">Plan ready</h2>
    <p class="hint"><?= (int) ($wb['nextRun'] ?? 1) > 1 ? 'Run ' . (int) $wb['nextRun'] . ' waits for your OK.' : 'Nothing has run yet.' ?><?php if ($r['price'] !== ''): ?> Run <?= (int) ($wb['nextRun'] ?? 1) ?> is expected to take <b class="n"><?= $h($r['about']) ?></b>, <?= $h($mins((float) $r['seconds'])) ?>.<?php endif ?><?php if ($waiting > 0): ?> It uses your <?= $waiting ?> <?= $waiting === 1 ? 'new note' : 'new notes' ?>.<?php endif ?> Check the plan in Details, change any line, then Proceed.</p>
  </div>
  <?php if (($r['crosses'] ?? null) === 'balance'): ?>
  <p class="msg warn" role="status">Your balance could not be read just now, so this waits for your OK.</p>
  <?php elseif (($r['crosses'] ?? null) !== null): ?>
  <p class="msg warn" role="status">That goes past your <?= number_format((int) $r['limit']) ?>-credit limit for asking first.</p>
  <?php endif ?>
  <span class="btns">
    <?= $action('stop', 'Cancel', 'btn ghost') ?>
    <a class="btn ghost" href="#details=plan" data-details="plan">See the plan</a>
  </span>
  <?php endif ?>
</section>
<?php endif ?>
<?php if ($all || $region === 'notes'):
  // "Your notes" in the steer box: when the next note is used, then each note as written, newest first, with its status.
  $notes = array_reverse((array) ($wb['notes'] ?? []));
  $next = (int) ($wb['nextRun'] ?? 1);
?>
<div id="wb-notes" class="notes"<?= $oob ?>>
  <p class="hint" id="wb-steer-note"><?= $status === 'running' && ($wb['run'] ?? null) !== null && (int) $wb['run'] < $next
      ? 'Run ' . (int) $wb['run'] . ' goes on as it is. Run ' . $next . ' uses your notes from its start.'
      : 'The next run uses your notes from its start.' ?></p>
  <?php if ($notes !== []): ?>
  <h4 class="notes-h">Your notes</h4>
  <ul class="notes-l">
    <?php foreach ($notes as $n): $used = ($n['run'] ?? null) !== null; ?>
    <li class="<?= $used ? 'used' : 'waiting' ?>"><span class="nt" dir="auto"><?= $h($n['text']) ?></span><span class="ns"><?= $h($n['status']) ?></span></li>
    <?php endforeach ?>
  </ul>
  <?php endif ?>
</div>
<?php endif ?>
<?php if ($all || $region === 'steern'): $nw = (int) ($wb['notesWaiting'] ?? 0); ?>
<span id="wb-steer-n"<?= $oob ?>><?php if ($nw > 0): ?><span class="nbadge n" aria-hidden="true"><?= $nw ?></span><span class="sr-only"> (<?= $nw === 1 ? '1 note waits' : $nw . ' notes wait' ?> for the next run)</span><?php endif ?></span>
<?php endif ?>
<?php if ($all || $region === 'chips'):
  // The command center's buttons (spec 6.4), for the state the search is in: before the first run Advanced setup and
  // Cancel; while it runs Pause, Stop and the views; when done Find more and the views (Export is the table's). A form posts the same
  // form as the header's button did, with the same target and confirm; a view opens over the table. All free: no AI.
  // Before the run (its first look running included: it is no run of its own), Cancel cancels the plan, whatever stage it is at.
  $planWaitsNow = ($status === 'waiting' && (($wb['ready'] ?? null) !== null || is_array($wb['pending']['question'] ?? null)) && ((int) ($wb['passes'] ?? 0) === 0 || !empty($wb['looked'])))
      || ($wb['look']['state'] ?? null) === \App\Lib\Harvester\Service\FirstLook::RUNNING;
  $cmdForm = static function (string $name, string $cmd, string $label, string $busyLabel, string $confirm = '') use ($id, $h): string {
      $url = '/datasets/' . $id . '/search/' . $name;
      return '<form class="inline" method="post" action="' . $h($url) . '" hx-post="' . $h($url) . '" hx-target="#wb-state" hx-swap="outerHTML"' . $confirm . '>'
          . '<button class="cc-cmd" type="submit" data-cmd="' . $h($cmd) . '" data-busy="' . $h($busyLabel) . '">' . $h($label) . '</button></form>';
  };
  $view = static fn(string $cmd, string $label): string => '<button class="cc-cmd" type="button" data-cmd="' . $h($cmd) . '">' . $h($label) . '</button>';
  $stopConfirm = ' data-confirm="' . $h(\App\Lib\Harvester\Service\SearchCopy::stopConfirm((int) $wb['count'], $wb['schedule'] ?? null)) . '"'
      . ' data-confirm-title="Stop this search?" data-confirm-ok="Stop" data-confirm-cancel="Keep running" data-confirm-variant="danger"';
  $views = $view('plan', 'Plan') . $view('columns', 'Columns') . $view('sources', 'Sources');
  $out = match (true) {
      $planWaitsNow => $view('setup', 'Advanced setup') . $cmdForm('stop', 'cancel', 'Cancel', 'Cancelling…'),
      $status === 'planning' => $cmdForm('stop', 'cancel', 'Cancel', 'Cancelling…') . $view('setup', 'Advanced setup'),
      $status === 'running' => $cmdForm('pause', 'pause', 'Pause', $busy['pause']) . $cmdForm('stop', 'stop', 'Stop', $busy['stop'], $stopConfirm) . $views,
      $status === 'paused' => $cmdForm('resume', 'resume', 'Resume', $busy['resume']) . $cmdForm('stop', 'stop', 'Stop', $busy['stop'], $stopConfirm) . $views,
      $status === 'waiting' => $cmdForm('stop', 'stop', 'Stop', $busy['stop'], $stopConfirm) . $views,
      default => $cmdForm('find-more', 'more', $findMore, $busy['find-more']) . $views,
  };
?>
<div id="wb-chips" class="cc-cmds" role="group" aria-label="Commands, free"<?= $oob ?>><?= $out ?></div>
<?php endif ?>
<?php if ($all || $region === 'ccpill'):
  // The command center's status, on its top line: "Needs you", "Run 2 · running", "Done".
  $runNo = ($wb['run'] ?? null) !== null ? (int) $wb['run'] : null;
  [$pillText, $pillCls] = match ($status) {
      'waiting' => ['Needs you', 'need'],
      'running' => [($runNo !== null ? 'Run ' . $runNo . ' · ' : '') . 'running', 'run'],
      'paused' => [($runNo !== null ? 'Run ' . $runNo . ' · ' : '') . 'paused', 'paused'],
      'planning' => ['Planning', 'plan'],
      'stopped' => ['Stopped', 'stopped'],
      default => ['Done', 'done'],
  };
?>
<span id="cc-pill" class="st <?= $h($pillCls) ?>"<?= $oob ?>><?= $h($pillText) ?></span>
<?php endif ?>
<?php if ($all || $region === 'spend'): (static function (array $wb, \Closure $h, string $oob): void { include __DIR__ . '/_state/spend.tpl.php'; })($wb, $h, $oob); endif ?>
<?php if ($all || $region === 'proposals'): (static function (array $wb, \Closure $h, string $oob): void { include __DIR__ . '/_state/proposals.tpl.php'; })($wb, $h, $oob); endif ?>
<?php if ($all || $region === 'suggest'): (static function (array $wb, \Closure $h, string $oob): void { include __DIR__ . '/_state/suggest.tpl.php'; })($wb, $h, $oob); endif ?>
<?php if ($all || $region === 'leave'): (static function (array $wb, string $oob): void { include __DIR__ . '/_state/leave.tpl.php'; })($wb, $oob); endif ?>
