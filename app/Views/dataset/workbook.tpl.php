<?php
/**
 * The search screen (/datasets/{id}): the command center on the left (_cc.tpl.php: the feed, the buttons, the prompt),
 * and on the right the table: the heading with Share and Export, the workbook (toolbar, cell bar, grid, sheets bar), and the
 * views that open over it (_details.tpl.php: Plan, Sources, Columns, Runs, Setup, Activity). Everything renders from server state, so a reload restores rows,
 * the sheet, the state and any pending decision; workbook.js then follows the live stream.
 *
 * Available: $ds (Dataset), $wb (Workbook::state()), $columns (field names), $grid
 * (Workbook::gridRow() rows: every one, cut ones too), $rowView ('found'|'confirmed'|'partly'|'cut': the row view the page opens on, wb-filters.js),
 * $rowsAfter (stream row cursor), $revAfter (stream row-update cursor: RunService::rowRev),
 * $showSources (the Sources count column is shown), $eventsAfter, $eventsRun, $feasNote (bool), $notice (one-line
 * error notice from ?err=, '' for none), $reviewLine (the reviewer's latest suggestion, one
 * sentence, '' for none), $pass (?Run: the grid shows only the rows this run added, from the
 * Details sheet's Runs tab), $passNo (its run number on screen: its cycle), $hidden (hidden column names)
 * and $hasRuns (names and types are fixed in the column menu once the search has run), $colWidths (column name => px, the
 * widths the person set on this search's grid: ColumnWidths, applied by wb-col-widths.js). The dataset's
 * leads not yet confirmed (stats.leads, Campaign\LeadBook) show as one count, their names behind it.
 */
$h      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id     = rawurlencode($ds->id);
$active = (bool) $wb['active'];
$wbCls  = trim('wb' . ($wb['status'] === 'running' ? ' running' : '') . ($wb['status'] === 'planning' ? ' planning' : '') . ($wb['zero'] ? ' is-zero' : ''));
$showSources = $showSources ?? true;
$ncols  = count($columns);
$view   = APP_VIEW_PATH . SEP . 'dataset' . SEP;
$state  = static function (string $region) use ($wb, $view): void { include $view . '_state.tpl.php'; };
$heading = trim($ds->objective) !== '' ? $ds->objective : $ds->name;
$pass   = $pass ?? null;
// The row views (wb-filters.js owns their rule; the page opens on Found or Cut): their counts at first paint, the rows the
// first view leaves out, and each view's line when it has no row. Confirmed and Partly confirmed (RowConfirmation) show
// while a row is partly confirmed.
$rowView = $rowView ?? 'found';
$viewN = ['found' => 0, 'confirmed' => 0, 'partly' => 0];
foreach ($grid as $g) {
    if ($g['state'] === 'cut') { continue; }
    $viewN['found']++;
    $viewN[($g['level'] ?? '') === 'partly' ? 'partly' : 'confirmed']++;
}
$outOfView = static fn(array $g): bool => match ($rowView) {
    'cut' => $g['state'] !== 'cut',
    'confirmed' => $g['state'] === 'cut' || ($g['level'] ?? '') === 'partly',
    'partly' => $g['state'] === 'cut' || ($g['level'] ?? '') !== 'partly',
    default => $g['state'] === 'cut',
};
$emptySays = ['found' => 'No rows yet.', 'confirmed' => 'No confirmed rows yet.', 'partly' => 'Every row is confirmed.', 'cut' => 'Nothing cut. Rows you cut show here.', 'complete' => 'No complete rows here.'];
$emptyNow = !$active && array_filter($grid, static fn(array $g): bool => !$outOfView($g)) === [];
// The export takes the confirmed rows unless the person picks All rows (the choice shows while a row is partly confirmed).
$allN = (int) $wb['count'];
$confN = (int) ($wb['confirmed'] ?? $allN);
$choice = $confN < $allN;
$noun = static fn(int $n): string => number_format($n) . ($n === 1 ? ' row' : ' rows');
$exportNote = $choice
    ? 'Exports the ' . number_format($confN) . ' confirmed ' . ($confN === 1 ? 'row' : 'rows') . ($active ? ' so far' : '')
    : ($active ? 'Exports the ' . $noun($allN) . ' so far' : 'Exports all ' . $noun($allN));
?>
<?php
  // The command center on the left (spec 6.4): open unless the person folded it, as they left it
  // (SettingsController::panelState), so the first paint is the final one.
  $panel = (array) ($panel ?? []);
  $panelOpen = !array_key_exists('open', $panel) || !empty($panel['open']);
?>
<div class="view live cc-on<?= $panelOpen ? '' : ' cc-folded' ?>" id="workbook" data-screen="workbook" data-dataset="<?= $h($ds->id) ?>"<?= $viewN['partly'] > 0 ? ' data-has-partly' : '' ?>
     data-stream="/datasets/<?= $h($id) ?>/stream" data-rows-after="<?= (int) $rowsAfter ?>" data-rev-after="<?= (int) ($revAfter ?? 0) ?>"
     data-events-after="<?= (int) $eventsAfter ?>" data-events-run="<?= $h((string) $eventsRun) ?>" data-plan-after="<?= (int) (($log ?? [])['planAfter'] ?? -1) ?>"
     data-view="<?= $h($rowView) ?>" data-next-row="<?= count($grid) + 2 ?>"<?= $pass !== null ? ' data-pass="' . $h($pass->id) . '"' : '' ?>>
  <?php include $view . '_cc.tpl.php'; ?>
  <main class="wb-main" aria-labelledby="wb-title">
  <div class="qbar">
    <button class="btn ghost sm cc-show" type="button" data-cc-show aria-controls="cc"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3.5 5.5 8l4.5 4.5"/></svg>Command center</button>
    <h1 id="wb-title" dir="auto"<?php $tip = trim($heading) . (trim($ds->request) !== '' && trim($ds->request) !== trim($heading) ? "\n\nYou asked: " . trim($ds->request) : ''); ?> title="<?= $h($tip) ?>"><?= $h($heading) ?></h1>
    <span class="wb-found hide-sm"><span data-cc-count><?= number_format((int) $wb['count']) ?></span> found · <span data-cc-complete><?= number_format((int) $wb['complete']) ?></span> complete</span>
    <?php /* Share: a read-only link to a frozen copy of the rows (ShareController; share-dialog.js opens the dialog). */ ?>
    <button class="btn ghost sm" type="button" id="wb-share" hx-get="/datasets/<?= $h($id) ?>/share" hx-target="#share-dlg" hx-swap="innerHTML" aria-haspopup="dialog" aria-controls="share-wrap"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6.5 9.5 9.5 6.5M7 4.5l1.2-1.2a2.6 2.6 0 0 1 3.7 3.7L10.7 8.2M9 11.5l-1.2 1.2a2.6 2.6 0 0 1-3.7-3.7l1.2-1.2"/></svg><span class="lbl">Share</span></button>
    <span class="mw" id="wb-export">
      <button class="btn sm" type="button" data-menu data-menu-target="#export-menu" aria-haspopup="true" aria-expanded="false"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 2v8M4.5 6.5 8 10l3.5-3.5M3 13.5h10"/></svg>Export</button>
      <?php $exportBase = \App\Controllers\DatasetController::exportFileName($ds, (string) $ds->id); ?>
      <div class="menu" id="export-menu" data-export="/datasets/<?= $h($id) ?>/export" data-count="<?= $allN ?>" data-confirmed="<?= $confN ?>" data-complete="<?= (int) $wb['complete'] ?>" data-complete-confirmed="<?= (int) ($wb['completeConfirmed'] ?? $wb['complete']) ?>" hidden>
        <p class="head" id="export-note"><?= $h($exportNote) ?></p>
        <?php /* Which rows (RowConfirmation): the confirmed ones by default, all of them with their level in a Confirmed column. */ ?>
        <div class="exp-rows" role="radiogroup" aria-label="Which rows to export" data-export-which<?= $choice ? '' : ' hidden' ?>>
          <label class="chk"><input type="radio" name="export-rows" value="confirmed" checked data-export-rows> Confirmed rows <small data-export-confn><?= number_format($confN) ?></small></label>
          <label class="chk"><input type="radio" name="export-rows" value="all" data-export-rows> All rows <small data-export-alln><?= number_format($allN) ?></small></label>
        </div>
        <a href="/datasets/<?= $h($id) ?>/export?format=csv" data-export-link data-export-name="<?= $h($exportBase) ?>.csv" data-export-fmt="csv">CSV <small data-export-n><?= $h($noun($choice ? $confN : $allN)) ?></small></a>
        <?php if (\App\Lib\Harvester\XlsxWriter::available()): ?><a href="/datasets/<?= $h($id) ?>/export?format=xlsx" data-export-link data-export-name="<?= $h($exportBase) ?>.xlsx" data-export-fmt="xlsx">Excel <small>.xlsx</small></a><?php endif ?>
        <button type="button" data-copy-all>Copy all <small>paste into Sheets</small></button>
        <hr>
        <label class="chk"><input type="checkbox" data-export-complete> Complete rows only <small data-export-cn><?= $h(number_format((int) ($choice ? ($wb['completeConfirmed'] ?? $wb['complete']) : $wb['complete']))) ?></small></label>
        <p class="msg info bare" id="export-status" role="status" hidden></p>
        <textarea id="export-copy" class="copybox" rows="4" readonly hidden aria-label="Press Ctrl+C to copy the rows"></textarea>
      </div>
    </span>
  </div>
  <div class="msgs" id="wb-msgs">
  <?php if ($pass !== null): ?>
    <p class="msg info act" role="status" data-wb-view>Showing the rows run <?= (int) ($passNo ?? 0) ?> added. <a href="/datasets/<?= $h($id) ?>">Show all rows</a></p>
  <?php endif ?>
  </div>

  <?php /* Regions the command center replaced on screen, kept for the answers that still name them (out of band). */ ?>
  <div class="cc-kept" hidden><?php $state('ready') ?><?php $state('notes') ?><?php $state('steern') ?><?php $state('ctl') ?></div>
  <div class="<?= $h($wbCls) ?>" id="wb">
    <div class="wb-tb">
      <?php $state('toolbar') ?>
      <span class="live-conn" id="wb-conn" role="status" hidden></span>
      <span class="grow"></span>
      <?php /* The row views as tabs along the table's top edge, each with its count, one at a time, and Complete only (a switch)
               with any of them (wb-filters.js). Confirmed and Partly confirmed (RowConfirmation) show while a row is partly
               confirmed: Found is both otherwise. */ ?>
      <div class="wb-filters" role="group" aria-label="Which rows to show">
        <span class="wb-tabs wb-filters__views" role="radiogroup" aria-label="Rows"><?php foreach (['found' => 'Found', 'confirmed' => 'Confirmed', 'partly' => '<span>Partly<span class="wb-tabs__long"> confirmed</span></span>', 'cut' => 'Cut'] as $v => $label): $on = $v === $rowView; ?><button type="button" role="radio" aria-checked="<?= $on ? 'true' : 'false' ?>" tabindex="<?= $on ? '0' : '-1' ?>" data-view="<?= $v ?>"<?= in_array($v, ['confirmed', 'partly'], true) && $viewN['partly'] === 0 && !$on ? ' hidden' : '' ?>><?= $v === 'partly' ? '<span class="lv-dot" aria-hidden="true"></span>' : '' ?><?= $label ?> <?php if ($v === 'cut'): $state('cutn'); else: ?><span class="n" data-view-n="<?= $v ?>"><?= number_format($viewN[$v]) ?></span><?php endif ?></button><?php endforeach ?></span>
        <button class="wb-switch wb-filters__complete" type="button" aria-pressed="false" data-complete-only><span class="wb-switch__track" aria-hidden="true"></span>Complete only</button>
      </div>
      <?php /* Adding a column is the command center's (the Columns pane, /add: spec item 21); the table keeps which columns show. */ ?>
      <?php if (!$wb['zero']) { $mode = 'cols'; include $view . '_column_menu.tpl.php'; } ?>
      <form class="bulk" id="wb-bulk" method="post" action="/datasets/<?= $h($id) ?>/rows/mark" hx-post="/datasets/<?= $h($id) ?>/rows/mark" hx-target="#wb-state" hx-swap="outerHTML" hidden>
        <?php /* Select all: every row the view shows, ticked or cleared at once; part ticked while some are (workbook.js). */ ?>
        <label class="pick-all"><input type="checkbox" id="wb-pick-all">Select all</label>
        <span class="hint" id="wb-picked" aria-live="polite">0 selected</span>
        <?php /* The view on screen picks the marks (wb-filters.js): Cut on Found, Confirmed and Partly confirmed, Restore on Cut (the
                 rows back, locked: no reason asked). Cut selected asks why once its cut is saved (workbook.js's reason picker). */ ?>
        <button class="btn sm" type="submit" name="mark" value="restore" data-busy="Saving…"<?= $rowView === 'cut' ? '' : ' hidden' ?>>Restore selected</button>
        <button class="btn ghost sm" type="submit" name="mark" value="cut" data-busy="Saving…"<?= $rowView === 'cut' ? ' hidden' : '' ?>>Cut selected</button>
      </form>
    </div>
    <?php /* The person's latest mark and its Undo, or what marks are for (spec item 22); then the rows that may be duplicates. */ ?>
    <?php $state('marks') ?>
    <?php $state('dupes') ?>


    <?php if (!$wb['zero']): ?>
      <div class="fx" id="wb-fx">
        <span class="ref" id="wb-ref"></span>
        <span class="cv" id="wb-val" dir="auto"></span>
        <span class="lbl">from</span>
        <span class="val" id="wb-from">Select a cell to see where it came from</span>
        <span class="why" id="wb-why" dir="auto" hidden></span>
        <span class="msg warn bare" id="wb-flag" hidden></span>
        <span class="why" id="wb-mk" dir="auto" role="status" hidden></span>
        <span class="mw fxmark">
          <button class="fxb" type="button" id="wb-mark" data-menu data-menu-target="#wb-mark-menu" aria-haspopup="true" aria-expanded="false" hidden>Wrong value</button>
          <div class="menu" id="wb-mark-menu" role="group" aria-label="Mark this value" hidden>
            <p class="head">What's wrong with it? It leaves the export.</p>
            <button type="button" data-cell-code="wrong_value" aria-pressed="false">Wrong value</button>
            <button type="button" data-cell-code="wrong_column" aria-pressed="false">Wrong column</button>
            <div data-move-list></div>
            <button type="button" data-cell-code="other_entity" aria-pressed="false">Another entry's <small>or the site's</small></button>
            <hr data-cell-clear hidden>
            <button type="button" data-cell-code="clear" hidden>Clear mark</button>
          </div>
        </span>
        <?php if (\App\Lib\Harvester\Refresh\RefreshSessions::on()): ?>
          <?php /* The versions of a value a refresh changed (refresh_core): loaded when opened (workbook.js), each earlier one restorable. */ ?>
          <span class="mw fxmark">
            <button class="fxb" type="button" id="wb-hist" data-menu data-menu-target="#wb-hist-menu" aria-haspopup="true" aria-expanded="false" hidden>History</button>
            <div class="menu hist" id="wb-hist-menu" role="group" aria-label="Versions of this value" hidden></div>
          </span>
        <?php endif ?>
      </div>
      <div class="gridbox" id="wb-gridbox" tabindex="0" aria-label="Results grid. Select a cell, then use the arrow keys to move.">
        <?php $colDefault = 150;   // a data column's least width, until the person sets one (wb-col-widths.js) ?>
        <table class="grid" style="min-width:<?= 40 + $ncols * $colDefault + ($showSources ? 104 : 0) + 120 + 74 ?>px" data-col-default="<?= $colDefault ?>" data-col-widths="<?= $h((string) json_encode((object) ($colWidths ?? []), JSON_UNESCAPED_UNICODE)) ?>">
          <colgroup><col style="width:40px"><?php foreach ($columns as $c): ?><col data-col="<?= $h($c) ?>"><?php endforeach ?><?php if ($showSources): ?><col class="nsrc"><?php endif ?><col class="src"><col class="actc"></colgroup>
          <thead id="wb-head"><?php $mode = 'head'; include $view . '_column_menu.tpl.php'; ?>
          </thead>
          <tbody id="wb-rows">
            <?php foreach ($grid as $i => $row): $n = $i + 2; $datasetId = $ds->id; $oob = false; $rowHidden = $outOfView($row); include $view . '_grid_row.tpl.php'; endforeach ?>
            <?php if ($active && $pass === null): for ($g = 0; $g < 3; $g++): ?>
              <tr class="ghost" aria-hidden="true"><td class="rh"><?= count($grid) + 2 + $g ?></td><?php for ($i = 0; $i <= $ncols + ($showSources ? 1 : 0); $i++): ?><td></td><?php endfor ?><td></td></tr>
            <?php endfor; endif ?>
          </tbody>
        </table>
        <?php /* One line for a view with no row in it, its words per view (wb-filters.js picks them). */ ?>
        <p class="hint wb-empty" id="wb-view-empty" role="status"<?php foreach ($emptySays as $k => $says): ?> data-<?= $k ?>="<?= $h($says) ?>"<?php endforeach ?><?= $emptyNow ? '' : ' hidden' ?>><?= $emptyNow ? $h($emptySays[$rowView]) : '' ?></p>
      </div>
      <button class="btn sm jump" type="button" id="wb-jump" hidden>Jump to newest</button>
    <?php endif ?>
    <?php if ($wb['zero']): ?><p class="hint wb-empty">No rows yet. What happened is in the command center.</p><?php endif ?>

    <div class="sheets">
      <span class="grow"></span>
      <span class="stat"><b id="wb-complete"><?= number_format((int) $wb['complete']) ?></b> complete</span>
    </div>
  </div>

  </main>

  <?php $datasetId = $ds->id; include $view . '_details.tpl.php'; ?>
</div>
<div class="modal-wrap share-wrap" id="share-wrap" hidden>
  <div class="modal card wide share-dlg" id="share-dlg" role="dialog" aria-modal="true" aria-labelledby="share-title"></div>
</div>
<link rel="stylesheet" href="/css/share.css?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/css/share.css') ?: '1' ?>">
<script type="module" src="/js/share-dialog.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/share-dialog.js') ?: '1' ?>"></script>
<script src="/js/workbook.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/workbook.js') ?: '1' ?>" defer></script>
<script src="/js/details.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/details.js') ?: '1' ?>" defer></script>
<script src="/js/cc.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/cc.js') ?: '1' ?>" defer></script>
<script type="module" src="/js/wb-col-widths.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/wb-col-widths.js') ?: '1' ?>"></script>
<script type="module" src="/js/wb-filters.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/wb-filters.js') ?: '1' ?>"></script>
<script type="module" src="/js/cc-spend-live.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/cc-spend-live.js') ?: '1' ?>"></script>
<script type="module" src="/js/cc-spend-pop.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/cc-spend-pop.js') ?: '1' ?>"></script>
<script type="module" src="/js/cc-run-anchor.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/cc-run-anchor.js') ?: '1' ?>"></script>
<script type="module" src="/js/proposal-card.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/proposal-card.js') ?: '1' ?>"></script>
<script type="module" src="/js/cc-resend.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/cc-resend.js') ?: '1' ?>"></script>
<script type="module" src="/js/cc-note-delete.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/cc-note-delete.js') ?: '1' ?>"></script>
<script type="module" src="/js/cc-echo.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/cc-echo.js') ?: '1' ?>"></script>
<script type="module" src="/js/activity-log.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/activity-log.js') ?: '1' ?>"></script>
<script type="module" src="/js/wb-add-column.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/wb-add-column.js') ?: '1' ?>"></script>
<?php if (\App\Lib\Harvester\Refresh\RefreshSessions::on()): ?><script type="module" src="/js/wb-changes.js?v=<?= @filemtime(dirname(__DIR__, 2) . '/Static/js/wb-changes.js') ?: '1' ?>"></script><?php endif ?>
