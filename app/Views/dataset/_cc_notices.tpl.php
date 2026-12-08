<?php
/**
 * What the workbook used to say above its table about the search, now in the command center's feed (the workbook holds
 * only what acts on rows or on the workbook itself): the leads not confirmed yet and the competitor-research warning,
 * each with its OK (dismissed for good for this search). The steering read again, the nothing-found card and "You can
 * leave this page" are _state.tpl.php regions, drawn in the feed too. The rules the self-check adjusted are no notice: the
 * run that uses them says so in its block (_cc_feed, AdjustedRules).
 *
 * Vars: $ds, $feasNote (bool), $state (the regions' renderer)
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = rawurlencode((string) $ds->id);
// OK on an informational notice: dismissed for good for this search (Workbook::dismissed, stored on the dataset).
$okNotice = static function (string $key, string $target) use ($h, $id): string {
    $url = '/datasets/' . $id . '/notices/dismiss';
    return '<span class="acts"><form class="inline" method="post" action="' . $h($url) . '" hx-post="' . $h($url) . '" hx-target="' . $h($target) . '" hx-swap="outerHTML">'
        . '<input type="hidden" name="key" value="' . $h($key) . '"><button class="btn ghost sm" type="submit" data-busy="Hiding…">OK</button></form></span>';
};
$searchKey = (string) ($ds->search['id'] ?? '');
$leads = array_values(array_filter((array) ($ds->stats['leads']['items'] ?? []), 'is_array'));
?>
<?php if ($leads !== [] && !\App\Lib\Harvester\Service\Workbook::dismissed($ds, 'leads:' . $searchKey)): $nl = count($leads); ?>
  <div class="msg info act leads" id="wb-leads" role="status"><details>
    <summary><b><?= $h(number_format($nl) . ($nl === 1 ? ' lead' : ' leads')) ?> not confirmed yet.</b> <?= $nl === 1 ? 'It was' : 'They were' ?> named on a page, but <?= $nl === 1 ? 'its' : 'their' ?> own page wasn't read, so <?= $nl === 1 ? 'it isn\'t a row and isn\'t' : 'they aren\'t rows and aren\'t' ?> exported.</summary>
    <ul><?php foreach ($leads as $l): ?><li dir="auto"><?= $h((string) ($l['name'] ?? '')) ?> <small>on <?= $h((string) ($l['host'] ?? '')) ?></small></li><?php endforeach ?></ul>
  </details><?= $okNotice('leads:' . $searchKey, '#wb-leads') ?></div>
<?php endif ?>
<?php $nc = (int) ($wb['needsCheck'] ?? 0); if ($nc > 0 && empty($wb['active'])): /* Rows a check left unconfirmed (RowChecks): not results until checked */ ?>
  <div class="msg info act" id="wb-check" role="status"><span><b><?= $h(number_format($nc) . ($nc === 1 ? ' row needs' : ' rows need')) ?> a check.</b> A check could not confirm <?= $nc === 1 ? 'it' : 'them' ?>, so <?= $nc === 1 ? 'it isn\'t' : 'they aren\'t' ?> in the results or the export until you restore <?= $nc === 1 ? 'it' : 'them' ?>.</span>
    <span class="acts"><button class="btn ghost sm" type="button" data-cc-check>Show <?= $nc === 1 ? 'it' : 'them' ?></button></span></div>
<?php endif ?>
<?php if (!empty($feasNote) && !\App\Lib\Harvester\Service\Workbook::dismissed($ds, 'feas')): ?>
  <div class="msg warn act feas" id="wb-feas" role="alert"><span>This looks like competitor research. Those sites often block automated visits, so expect fewer rows and a higher cost.</span><?= $okNotice('feas', '#wb-feas') ?></div>
<?php endif ?>
