<?php
/**
 * A share link's page (/s/<token>): the request, "Collected on", "Run your own search", then the frozen copy's table
 * (_table.tpl.php). When the search found more rows than a copy holds, one line says how many show.
 *
 * Available: $pv {copy, title, ownSearch, maxRows}.
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$copy = (array) ($pv['copy'] ?? []);
$shown = count((array) ($copy['rows'] ?? []));
$total = (int) ($copy['total'] ?? $shown);
$collected = (string) ($copy['collected'] ?? '');
?>
<article class="pub-doc">
  <h1 class="pub-h" dir="auto"><?= $h($pv['title'] ?? '') ?></h1>
  <div class="pub-bar">
    <?php if (($day = \App\Lib\Share\PublicPages::day($collected)) !== ''): ?>
    <p class="pub-meta">Collected on <time datetime="<?= $h($collected) ?>"><?= $h($day) ?></time></p>
    <?php endif ?>
    <a class="btn primary sm" href="<?= $h($pv['ownSearch'] ?? '/') ?>">Run your own search</a>
  </div>
  <?php if ($total > $shown): ?>
  <p class="pub-note">Showing the first <?= number_format($shown) ?> of <?= number_format($total) ?> rows.</p>
  <?php endif ?>
  <?php include __DIR__ . '/_table.tpl.php'; ?>
</article>
