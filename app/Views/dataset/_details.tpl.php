<?php
/**
 * The search's views, over the table (spec 6.4): Plan, Sources, Columns, Runs, Changes (refresh_core on), Setup and Activity open as a sheet over
 * the table area, never in the command center; the table fills the right again when it is closed. Each view loads by
 * HTMX into #details-pane every time it is shown (so it always reflects server state): Plan the plan card
 * (PlanCardController, read only once the search has run), the others their Details tab (DatasetController::details).
 * details.js opens and closes it (the command center's buttons, [data-details] links, a #details={view} address); Esc
 * or the close button closes it and gives the focus back to what opened it. On a phone it covers the screen.
 *
 * Vars: $datasetId
 */
$h    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$base = '/datasets/' . rawurlencode($datasetId) . '/details/';
$views = ['plan' => ['Plan', '/datasets/' . rawurlencode($datasetId) . '/plan-card'], 'sources' => ['Sources', $base . 'sources'], 'columns' => ['Columns', $base . 'columns'],
    'runs' => ['Runs', $base . 'runs'], 'setup' => ['Setup', $base . 'setup'], 'activity' => ['Activity', $base . 'activity']];
// What each refresh changed (the parked refresh_core): its own view, after Runs, only while the switch is on.
if (\App\Lib\Harvester\Refresh\RefreshSessions::on()) {
    $views = array_slice($views, 0, 4, true) + ['changes' => ['Changes', $base . 'changes']] + array_slice($views, 4, null, true);
}
?>
<aside class="sheet" id="details" aria-label="Search views" data-base="<?= $h($base) ?>" hidden>
  <div class="sh-head">
    <h2 id="details-title">Views</h2>
    <button class="circ sm" type="button" data-details-close aria-label="Close and show the table" title="Close and show the table"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8"/></svg></button>
  </div>
  <div class="tabs" role="tablist" aria-label="Search views">
    <?php foreach ($views as $vid => [$label, $url]): ?>
      <button role="tab" type="button" id="dt-<?= $h($vid) ?>" aria-selected="false" aria-controls="details-pane" tabindex="-1" data-tab="<?= $h($vid) ?>" data-busy="off" hx-get="<?= $h($url) ?>" hx-target="#details-pane" hx-swap="innerHTML"><?= $h($label) ?></button>
    <?php endforeach ?>
  </div>
  <div class="pane" id="details-pane" role="tabpanel" tabindex="-1">
    <p class="pane-loading"><span class="spin" aria-hidden="true"></span>Loading…</p>
  </div>
</aside>
