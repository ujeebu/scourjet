<?php
/**
 * The command center (spec 6.4, the operator's direction of 2026-11-19, option A): a fixed, full-height frame on the
 * left, 400 px wide, that never scrolls with the page (the table area scrolls on its own). Its top line only: back to
 * the searches, its status ("Needs you", "Run 2 · running", "Done") and beside it what the search spent, one short figure
 * whose popover holds the details (the state's spend region, #cc-spend; spec item 19: no search name here, the table's
 * title says it), the "⋯" menu and the fold button (open unless the person folded it; remembered:
 * SettingsController::panelState). Then the feed
 * (_cc_feed.tpl.php), then the bottom: the buttons for the state (free), the prompt, and the cost hint. Plan, Sources,
 * Columns, Runs and Setup open as a sheet over the table, never here (details.js). On a phone it is the main screen,
 * with "Table · N" to see the rows (cc.js).
 *
 * Vars: $ds, $wb, $state, $feedItems, $planHtml, $assistHint, $panel, $assistant (an assistant is installed: questions too)
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cid = rawurlencode((string) $ds->id);
$firstRun = ((int) ($wb['passes'] ?? 0) === 0 || !empty($wb['looked'])) && in_array((string) $wb['status'], ['waiting', 'planning'], true);   // its first looks aside
$asks = !empty($assistant);
$placeholder = $firstRun ? ($asks ? 'Ask a question, steer the search, or change the plan' : 'Change the plan in your words')
    : ($asks ? 'Ask about the rows, or steer the search' : 'Steer the search in your words');
$hint = $assistHint ?? ['cost' => ''];   // false once the account sent its tenth message
$cmdList = [];
foreach (\App\Lib\Harvester\Service\AssistCommands::ALL as $cn => $cc) { $cmdList[] = ['name' => $cn, 'slash' => $cc['slash'], 'what' => \App\Lib\Harvester\Service\AssistCommands::WHAT[$cn]]; }
$slashOn = !array_key_exists('slash', (array) ($panel ?? [])) || !empty($panel['slash']);
$startOver = $wb['startOver'] ?? null;
?>
<aside class="cc" id="cc" aria-label="Command center" data-cmds="<?= $h((string) json_encode($cmdList, JSON_UNESCAPED_UNICODE)) ?>" data-slash="<?= $slashOn ? '1' : '0' ?>">
  <div class="cc-rail">
    <button class="circ sm" type="button" data-cc-fold aria-controls="cc" aria-expanded="false" aria-label="Show the command center" title="Show the command center"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6.5 3.5 11 8l-4.5 4.5M3 3v10"/></svg></button>
  </div>
  <div class="cc-top">
    <a class="cc-back" href="/searches" aria-label="All searches" title="All searches"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3.5 5.5 8l4.5 4.5"/></svg></a>
    <?php $state('ccpill') ?>
    <?php $state('spend') ?>
    <details class="cc-more mw">
      <summary class="circ sm" aria-label="Search menu" title="Search menu"><svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="8" r="1.4"/><circle cx="8" cy="8" r="1.4"/><circle cx="12.5" cy="8" r="1.4"/></svg></summary>
      <div class="menu">
        <button class="mi" type="button" data-cmd="runs">Runs</button>
        <button class="mi" type="button" data-cmd="activity">Activity</button>
        <button class="mi" type="button" data-cmd="setup">Setup</button>
        <?php if ($startOver !== null): ?><form class="inline" method="post" action="/datasets/<?= $h($cid) ?>/start-over" data-confirm="<?= $h($startOver) ?>" data-confirm-title="Start over" data-confirm-variant="danger" data-confirm-ok="Start over"><button class="mi" type="submit" data-busy="Starting over…">Start over</button></form><?php endif ?>
      </div>
    </details>
    <button class="cc-table btn sm" type="button" data-cc-table aria-controls="wb">Table · <span data-cc-count><?= number_format((int) $wb['count']) ?></span></button>
    <button class="circ sm cc-fold" type="button" data-cc-fold aria-controls="cc" aria-expanded="true" aria-label="Fold the command center" title="Fold the command center"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.5 3.5 5 8l4.5 4.5M13 3v10"/></svg></button>
  </div>
  <?php if (($notice ?? '') !== ''): /* an error from a save that went through a page load (?err=): above the feed, which is drawn again as the search moves */ ?>
    <p class="msg err" role="alert" tabindex="-1" data-focus-on-load><?= $notice /* string vars arrive HTML-escaped from the view layer */ ?><button class="msg-x" type="button" aria-label="Dismiss" title="Dismiss">✕</button></p>
  <?php endif ?>
  <div class="cc-feed" id="cc-feed" role="log" aria-live="off" aria-label="What happened in this search" tabindex="0" data-feed="/datasets/<?= $h($cid) ?>/feed">
    <?php (static function (array $items, array $wb, \App\Lib\Harvester\Domain\Dataset $ds, bool $feasNote, string $datasetId, \Closure $state, ?\Closure $planHtml): void { include __DIR__ . '/_cc_feed.tpl.php'; })($feedItems, $wb, $ds, (bool) ($feasNote ?? false), (string) $ds->id, $state, $planHtml ?? null); ?>
  </div>
  <div class="cc-foot">
    <?php $state('chips') ?>
    <form class="cc-form" id="cmp-form" method="post" action="/datasets/<?= $h($cid) ?>/assist" hx-post="/datasets/<?= $h($cid) ?>/assist" hx-target="#cc-feed" hx-swap="beforeend" data-composer>
      <?php /* "Send it as a change" under a question's reply sets as_change (cc-resend.js): the words go the change path even when they ask;
               "Ask it as a question" under a note sets as_question: the assistant answers them even when they read as a change */ ?>
      <input type="hidden" name="as_change" id="cmp-as-change" value="">
      <input type="hidden" name="as_question" id="cmp-as-question" value="">
      <label class="sr-only" for="cmp-text"><?= $h($placeholder) ?></label>
      <textarea id="cmp-text" name="text" rows="2" maxlength="2000" autocomplete="off" dir="auto" aria-describedby="cmp-hint" aria-controls="cmp-cmds"
        placeholder="<?= $h($placeholder) ?>"></textarea>
      <button class="cc-send" type="submit" aria-label="Send" title="Send"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 13V3.5M4 7.5l4-4 4 4"/></svg></button>
      <ul class="cmp-cmds" id="cmp-cmds" role="listbox" aria-label="Commands" hidden></ul>
    </form>
    <p class="cc-hint" id="cmp-hint"><?php
      // Until the account's tenth message: what one typically costs, measured (AssistLog), never a typed figure.
      if ($hint === false): ?>Buttons are free. Type / for a command.<?php
      elseif ($hint['cost'] !== ''): ?><?= $asks ? 'An answer' : 'A change' ?> costs <?= $h($hint['cost']) ?>. Buttons are free.<?php
      else: ?>Buttons are free. <?= $asks ? 'An answer' : 'A change' ?> uses AI.<?php endif ?></p>
  </div>
</aside>
