<?php
/**
 * The decision strip after a column is added to a finished search: fill it for the existing
 * rows now (a fill-only pass, SearchLoop::fill) or later (it stays empty). Swapped out of band
 * into #wb-strip (announced politely, focus on Fill now); either answer swaps the state regions
 * back. A search at its credit cap can't be filled: a red notice says so instead.
 *
 * Available: $datasetId, $field (the new column's name), $est (RunService::fillEstimate), $price (its price in the
 * edition's units with its "about": "about 101 credits (about $0.02)", "about 3 credits and under $0.01 of AI"),
 * $capped (the search has spent its credit cap), $maxCredits.
 */
use App\Lib\Harvester\Service\Workbook;

$h     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id    = rawurlencode((string) $datasetId);
$n     = (int) $est['usable'];   // the rows it can be read for (a detail link, or an own site)
$m     = (int) $est['rows'];
$label = Workbook::label($field);
$act   = static function (string $name, string $label, string $cls, string $extra = '', string $attr = '') use ($id, $h): string {
    $url = '/datasets/' . $id . '/search/' . $name;
    return '<form class="inline" method="post" action="' . $h($url) . '" hx-post="' . $h($url) . '" hx-target="#wb-state" hx-swap="outerHTML">'
        . $extra . '<button class="' . $h($cls) . '" type="submit"' . $attr . '>' . $h($label) . '</button></form>';
};
?>
<div id="wb-strip" hx-swap-oob="true" aria-live="polite">
  <?php if (!empty($capped)): ?>
    <p class="msg err" role="alert">Can't fill <?= $h($label) ?>: this search has used its <?= number_format((int) $maxCredits) ?>-credit limit<?= \App\Lib\Account\CostDisplay::hosted() ? ', AI included' : '' ?>. Raise Max credits in <a href="#details=setup" data-details="setup">Setup</a> to fill it.</p>
  <?php else: ?>
  <div class="strip" role="region" aria-label="Needs your decision">
    <span>Fill <b><?= $h($label) ?></b> for <?= $n < $m ? number_format($n) . ' of the ' . number_format($m) : 'the ' . number_format($n) ?> existing <?= ($n < $m ? $m : $n) === 1 ? 'row' : 'rows' ?>? <b><?= $h(ucfirst((string) $price)) ?></b> (<?= number_format((int) $est['cached']) ?> <?= (int) $est['cached'] === 1 ? 'row' : 'rows' ?> from saved pages, <?= number_format((int) $est['fresh']) ?> <?= (int) $est['fresh'] === 1 ? 'needs' : 'need' ?> a fresh read).</span>
    <?= $act('later', 'Later', 'btn ghost') ?>
    <?= $act('fill', 'Fill now', 'btn', '<input type="hidden" name="field" value="' . $h($field) . '">', ' autofocus data-busy="Starting…"') ?>
  </div>
  <?php endif ?>
</div>
