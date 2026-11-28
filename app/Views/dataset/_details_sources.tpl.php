<?php
/**
 * Details, Sources: each host with the rows it gave and a state pill, plus why and what was
 * done about it (RunService::sourcesFor; this was the Run tab's Coverage panel). A host the
 * search's frontier walked also shows its pages, new entities, merges and credits.
 *
 * Vars: $sources (list of {host, rows, state, reason, next, pages, new, merged, credits, recipe_pages?})
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$tagClass = ['working' => 'open', 'filling in' => 'open', 'open' => 'open', 'used up' => 'used', 'dry' => 'dry', 'thin' => 'dry', 'blocked' => 'bad', 'empty' => 'dry', 'not found' => 'dry', 'dropped' => 'mute', 'skipped' => 'mute'];
$n = static fn(int $v, string $one, string $many): string => number_format($v) . ' ' . ($v === 1 ? $one : $many);
?>
<?php if ($sources === []): ?>
  <p class="hint">No sources yet. They show up here once a run starts reading them.</p>
<?php else: ?>
  <div class="rowlist srclist">
    <?php foreach ($sources as $s): ?>
      <div>
        <span class="t">
          <b dir="auto"><?= $h($s['host']) ?></b>
          <?php if (($s['pages'] ?? null) !== null): ?><small><?= $h($n((int) $s['pages'], 'page', 'pages') . ' · ' . number_format((int) $s['new']) . ' new · ' . number_format((int) $s['merged']) . ' merged · ' . $n((int) round((float) $s['credits']), 'credit', 'credits')) ?></small><?php endif ?>
          <?php if ((int) ($s['recipe_pages'] ?? 0) > 0): ?><small><?= $h($n((int) $s['recipe_pages'], 'detail page', 'detail pages') . ' read by a learned recipe, with no AI call') ?></small><?php endif ?>
          <?php if ($s['reason'] !== null): ?><small dir="auto"><?= $h($s['reason']) ?></small><?php endif ?>
          <?php if ($s['next'] !== null): ?><small dir="auto"><?= $h($s['next']) ?></small><?php endif ?>
        </span>
        <span class="time"><?= number_format((int) $s['rows']) ?> row<?= (int) $s['rows'] === 1 ? '' : 's' ?></span>
        <span class="tag <?= $h($tagClass[$s['state']] ?? '') ?>"><?= $h($s['state']) ?></span>
      </div>
    <?php endforeach ?>
  </div>
  <p class="hint">Open sources still have pages to read; Find more continues them. Blocked and thin sources are left out of the next run for you. Skipped sources are sites known to block automated visits; they are never read.</p>
<?php endif ?>
