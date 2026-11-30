<?php
/**
 * Details, Runs: each run of the search, newest first, by its number on screen (the engine's pass,
 * numbered across the search), grouped by the start it belongs to (a start, a Find more, a scheduled
 * repeat). A run shows the new rows, what it spent (the words its block in the command center says, from
 * SpendSummary: RunGroups), duration and how it ended; clicking it filters the grid to its rows.
 *
 * Vars: $datasetId, $groups (RunGroups::of: list of {title, started, current, passes: list of {id, n, status, live,
 * date, rows, spend, seconds, end}})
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
        <?php foreach ($g['passes'] as $p): ?>
          <a class="pass" href="<?= $h($href . rawurlencode($p['id'])) ?>">
            <span class="t">
              <b><?= $h(\App\Lib\Harvester\Service\FirstLook::runName((int) $p['n'])) ?><?= $p['date'] !== '' ? ' · ' . $h($p['date']) : '' ?></b>
              <small><?= $h($p['end']) ?></small>
            </span>
            <span class="time">+<?= number_format((int) $p['rows']) ?><?= $p['spend'] !== '' ? ' · ' . $h($p['spend']) : '' ?><?= $p['seconds'] !== null ? ' · ' . $h($dur($p['seconds'])) : '' ?></span>
            <span class="tag <?= $p['live'] ? 'open' : 'used' ?>"><?= $p['live'] ? 'running' : 'done' ?></span>
          </a>
        <?php endforeach ?>
      </div>
    </section>
  <?php endforeach ?>
  <p class="hint">Each run adds only new rows; duplicates are skipped. Click a run to see the rows it added.</p>
<?php endif ?>
