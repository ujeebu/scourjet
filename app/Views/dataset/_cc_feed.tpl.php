<?php
/**
 * The command center's feed (spec 6.4), oldest first, the newest at the bottom where it opens (CommandFeed::items):
 * the request as the person wrote it; one block per run ("Run 1 · done · 42 rows, 31 complete · 1,180 credits", what it
 * spent in [data-cc-run-spend] from SpendSummary, so far while it runs; "Show the log" opening that run's lines in Activity's Full log, over the table;
 * a running one with its newest lines, live); the reviewer's suggestion
 * after the newest finished run ("Use this as a change" puts it in the prompt, "Why?" opens Activity); each message sent from the
 * prompt with its reply (_cc_reply); the notes saved some other way with their status and Delete note (_cc_note_delete), a
 * deleted one marked "Deleted". Then what is current: planning's
 * step, the question and the plan card before the first run (inline, editable), a decision the search waits for (the
 * strip), the engine's proposals. GET /datasets/{id}/feed renders it again when the search's state changes (cc.js).
 *
 * Vars: $items, $wb, $ds, $feasNote, $datasetId, $state (the regions' renderer), $planHtml (a closure giving the plan card's HTML, '' when
 * no plan waits)
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = rawurlencode((string) $datasetId);
$status = (string) ($wb['status'] ?? '');
$n = static fn(int $v, string $one, string $many): string => number_format($v) . ' ' . ($v === 1 ? $one : $many);
?>
<?php foreach ($items as $it): ?>
  <?php if ($it['type'] === 'you'): ?>
    <p class="cc-you" dir="auto"><span class="sr-only">You asked: </span><?= nl2br($h($it['text'])) ?></p>
  <?php elseif ($it['type'] === 'run'):
    // How it stands (CommandFeed: "done" only for a run that finished; the run the search stopped in is "stopped").
    // A running one's new rows follow the table as the stream finds them (cc.js: the stream's run_rows frames).
    $parts = $it['live']
        ? [$h('running'), '<span data-cc-run-rows>' . $h($n($it['rows'], 'new row', 'new rows')) . '</span> so far']
        // "42 rows, 30 confirmed, 31 complete": the confirmed among them said when not all are (RowConfirmation), as Details, Runs says it.
        : [$h((string) $it['state']), $h($n($it['rows'], 'row', 'rows') . (isset($it['confirmed']) && (int) $it['confirmed'] < (int) $it['rows'] ? ', ' . number_format((int) $it['confirmed']) . ' confirmed' : '') . ', ' . number_format($it['complete']) . ' complete')];
    $runName = (string) ($it['name'] ?? 'Run ' . (int) $it['n']);
    $spend = (string) ($it['spend'] ?? '');
    // The run that looks for more rows with the rules adjusted after the run before it says so while it runs, with what
    // changed under it, and asks nothing (AdjustedRules::live); once it ends the line goes (Details, Runs keeps it).
    $adj = $it['live'] && is_array($ra = $wb['runAdjusted'] ?? null) && ($ra['runId'] ?? '') === $it['id'] ? $ra : null;
  ?>
    <section class="cc-run<?= $it['live'] ? ' live' : '' ?>" id="cc-run-<?= $h($it['id']) ?>" data-run-id="<?= $h($it['id']) ?>" data-run-n="<?= (int) $it['n'] ?>" aria-label="<?= $h($runName) ?>">
      <p class="cc-run-h"><?php if ($it['live']): ?><span class="dot run" aria-hidden="true"></span><?php endif ?><b><?= $h($runName) ?></b> <span><?= implode(' · ', $parts) ?><?php if ($spend !== ''): ?> · <span data-cc-run-spend><?= $h($spend) ?></span><?php endif ?></span></p>
      <?php if ($adj !== null): ?>
      <div class="cc-run-adj" data-cc-adjusted>
        <p><?= $h(\App\Lib\Harvester\Service\AdjustedRules::liveLine((int) $adj['run'], $adj['after'])) ?></p>
        <details class="adj-what"><summary>What changed</summary><ul><?php foreach ($adj['changes'] as $c): ?><li dir="auto"><?= $h($c) ?></li><?php endforeach ?></ul></details>
      </div>
      <?php endif ?>
      <?php if ($it['live'] || !empty($it['ending'])): /* ending: its pass end's lines still come */ ?>
      <ul class="cc-lines" data-cc-lines><?php foreach ($it['lines'] as $l): $since = (string) ($l['since'] ?? ''); /* a step still going: the live line, its time going (sj.js) */ ?><li dir="auto"<?= $l['err'] ? ' class="err"' : ($since !== '' ? ' class="step-now" data-since="' . $h($since) . '"' : '') ?> data-seq="<?= (int) $l['seq'] ?>"><?= $since !== '' ? '<span class="spin" aria-hidden="true"></span>' : '' ?><?= $h(mb_strimwidth($l['msg'], 0, 140, '…')) ?></li><?php endforeach ?></ul>
      <?php endif ?>
      <button class="textbtn cc-log-btn" type="button" data-cc-log="<?= $h($it['id']) ?>" aria-controls="details"><?= $it['live'] ? 'Show the full log' : 'Show the log' ?></button>
    </section>
  <?php elseif ($it['type'] === 'review'): ?>
    <div class="cc-said cc-review"><span class="cc-who">ScourJet</span>
      <div class="cc-bubble"><p dir="auto"><span class="cc-k">After run <?= (int) $it['n'] ?>:</span> <?= $h($it['text']) ?></p>
        <p class="cc-links"><button class="textbtn" type="button" data-cc-fill="<?= $h($it['text']) ?>">Use this as a change</button><a href="#details=activity" data-details="activity">Why?</a></p></div>
    </div>
  <?php elseif ($it['type'] === 'exchange'):
    (static function (array $it, string $datasetId, array $wb): void { $words = $it['words']; $reply = $it['reply']; $card = $it['card'] ?? null; $live = false; include __DIR__ . '/_cc_reply.tpl.php'; })($it, (string) $datasetId, $wb);
  elseif ($it['type'] === 'note'): $gone = !empty($it['deleted']); ?>
    <div class="cc-x">
      <p class="cc-you" dir="auto"><span class="sr-only">You: </span><?= $h($it['text']) ?></p>
      <div class="cc-said"><span class="cc-who">ScourJet</span><div class="cc-bubble"><p><?= $h(\App\Lib\Harvester\Service\SearchCopy::noteSaved()) ?></p><span class="cc-chip<?= $it['used'] ? ' used' : '' ?><?= $gone ? ' deleted' : '' ?>"><?= $h($it['status']) ?></span></div><?php
        if (!$gone && ($it['id'] ?? '') !== '') { (static function (\Closure $h, string $datasetId, string $noteId, string $text): void { include __DIR__ . '/_cc_note_delete.tpl.php'; })($h, (string) $datasetId, (string) $it['id'], (string) $it['text']); } ?></div>
    </div>
  <?php endif ?>
<?php endforeach ?>
<?php /* What the workbook used to say about the search: the steering read again, the leads, the competitor-research warning, nothing found. */ ?>
<?php $state('said') ?>
<?php include __DIR__ . '/_cc_notices.tpl.php'; ?>
<?php $state('zero') ?>
<?php if ($status === 'planning'): $step = $wb['step'] ?? null; ?>
  <p class="cc-sys" data-cc-planning><span class="spin" aria-hidden="true"></span><span>Planning<?= is_array($step) && ($step['label'] ?? '') !== '' ? ' · ' . $h($step['label']) : '' ?></span></p>
<?php endif ?>
<?php $card = isset($planHtml) && $planHtml instanceof \Closure ? (string) $planHtml() : ''; if ($card !== ''): ?>
  <div class="cc-said cc-plan"><span class="cc-who"><?= is_array($wb['pending']['question'] ?? null) ? 'ScourJet' : (!empty($wb['looked']) || ($wb['look']['state'] ?? null) === \App\Lib\Harvester\Service\FirstLook::RUNNING ? 'The plan for the run' : 'The plan for run ' . (int) ($wb['nextRun'] ?? 1)) ?></span><?= $card ?></div>
<?php endif ?>
<?php $state('strip') ?>
<?php $state('proposals') ?>
<?php $state('suggest') ?>
<?php $state('leave') ?>
