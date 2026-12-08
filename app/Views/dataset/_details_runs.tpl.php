<?php
/**
 * Details, Runs: each run of the search, newest first, by its number on screen (the engine's pass,
 * numbered across the search), grouped by the start it belongs to (a start, a Find more, a scheduled
 * repeat). A run shows the new rows (and how many are confirmed, when not all), what it spent (the words its block in the command center says, from
 * SpendSummary: RunGroups), duration and how it ended; clicking it filters the grid to its rows.
 *
 * A run that looked for more rows with the rules adjusted after the run before it says so under its row, what changed
 * behind the disclosure ("Rules adjusted after run 3"), for good.
 *
 * Vars: $datasetId, $groups (RunGroups::of: list of {title, started, current, passes: list of {id, n, status, live,
 * date, rows, confirmed, spend, seconds, end, adjusted}})
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$dur = static fn(?int $s): string => $s === null ? '' : ($s < 60 ? 'under a minute' : number_format((int) ceil($s / 60)) . ' min');
$href = '/datasets/' . rawurlencode($datasetId) . '?pass=';
?>
<?php if ($groups === []): ?>
  <p class="hint">No runs yet. The first one starts once the plan is ready.</p>
<?php else: ?>
  <?php foreach ($groups as $g): ?>
    <section class="run-group">
      <h3><?= $h($g['title']) ?><?php if (($g['started'] ?? '') !== ''): ?> <small>started <?= $h($g['started']) ?></small><?php endif ?></h3>
      <div class="rowlist">
        <?php foreach ($g['passes'] as $p): $adj = $p['adjusted'] ?? null; ?>
          <a class="pass<?= $adj !== null ? ' has-adj' : '' ?>" href="<?= $h($href . rawurlencode($p['id'])) ?>">
            <span class="t">
              <b><?= $h(\App\Lib\Harvester\Service\FirstLook::runName((int) $p['n'])) ?><?= $p['date'] !== '' ? ' · ' . $h($p['date']) : '' ?></b>
              <small><?= $h($p['end']) ?></small>
            </span>
            <span class="time">+<?= number_format((int) $p['rows']) ?><?= ($p['confirmed'] ?? null) !== null && (int) $p['confirmed'] < (int) $p['rows'] ? ', ' . number_format((int) $p['confirmed']) . ' confirmed' : '' ?><?= $p['spend'] !== '' ? ' · ' . $h($p['spend']) : '' ?><?= $p['seconds'] !== null ? ' · ' . $h($dur($p['seconds'])) : '' ?></span>
            <span class="tag <?= $p['live'] ? 'open' : 'used' ?>"><?= $p['live'] ? 'running' : 'done' ?></span>
          </a>
          <?php if ($adj !== null): ?>
          <details class="pass-adj adj-what"><summary><?= $h(\App\Lib\Harvester\Service\AdjustedRules::heading((int) $adj['after'])) ?></summary><ul><?php foreach ($adj['changes'] as $c): ?><li dir="auto"><?= $h($c) ?></li><?php endforeach ?></ul></details>
          <?php endif ?>
        <?php endforeach ?>
      </div>
    </section>
  <?php endforeach ?>
  <p class="hint">Each run adds only new rows; duplicates are skipped. Click a run to see the rows it added.</p>
<?php endif ?>
