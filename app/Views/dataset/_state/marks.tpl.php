<?php
/**
 * The line under the workbook's toolbar about the person's marks (spec item 22, #wb-marks). While the latest mark can be
 * taken back (MarkUndo::WINDOW): what it did, and Undo ("2 rows cut · Undo", "1 row restored · Undo", "Value marked
 * wrong · Undo", "Mark cleared · Undo"). After Undo, how it went ("Undone.", "Undone for 1 of 2 rows. The others changed
 * since."). Once a run has read the marks (MarkUndo: used), no Undo: "A run already used these marks. Restore rows from the
 * Cut view." Otherwise what marks are for: "Your marks teach the next run." Undo posts the mark's id to
 * /datasets/{id}/rows/undo (MarksController::undo), which answers with the state's regions, this line among them (a button
 * of its own, as a row's Cut and Restore are: a paragraph holds no form).
 *
 * Included by _state.tpl.php (region 'marks') in a scope of its own, with its $wb, $h and $oob.
 */
$m = is_array($wb['lastMark'] ?? null) ? $wb['lastMark'] : null;
$undone = is_array($m['undone'] ?? null) ? $m['undone'] : null;
$url = '/datasets/' . rawurlencode((string) $wb['datasetId']) . '/rows/undo';
$said = 'Your marks teach the next run.';
$canUndo = false;
if ($m !== null && !empty($m['used'])) {
    // A run read these marks into the search's rules: Undo cannot put them back exactly any more (MarkUndo::latest).
    $said = 'A run already used these marks. ' . match ((string) $m['mark']) {
        'cut' => 'Restore rows from the Cut view.',
        default => 'Mark the rows again to change them.',
    };
} elseif ($m !== null && $undone !== null) {
    [$k, $n] = [(int) $undone['restored'], (int) $undone['of']];
    $said = $k === $n ? 'Undone.' : ($n === 1 ? 'Not undone. It changed since.' : 'Undone for ' . $k . ' of ' . $n . ' rows. The others changed since.');
} elseif ($m !== null && is_array($m['cell'] ?? null)) {
    $said = $m['mark'] === 'clear' ? 'Mark cleared' : 'Value marked wrong';
    $canUndo = true;
} elseif ($m !== null) {
    $n = (int) $m['count'];
    $was = array_unique(array_column((array) $m['rows'], 'state'));
    // keep and clear: sent by scripts and older pages only (the workbook's rows have Cut and Restore).
    $did = match ((string) $m['mark']) {
        'keep' => 'kept',
        'cut' => 'cut',
        'restore' => 'restored',
        default => $was === ['kept'] ? 'no longer kept' : 'restored',
    };
    $said = number_format($n) . ($n === 1 ? ' row ' : ' rows ') . $did;
    $canUndo = true;
}
?>
<p id="wb-marks" class="wb-marks<?= $canUndo ? ' wb-marks--undo' : '' ?>" role="status"<?= $oob ?><?= $wb['zero'] ? ' hidden' : '' ?>><span><?= $h($said) ?></span><?php if ($canUndo): ?><span aria-hidden="true"> · </span><button class="textbtn wb-marks__undo" type="button" hx-post="<?= $h($url) ?>" hx-vals="<?= $h((string) json_encode(['undo' => (string) $m['id']])) ?>" hx-target="#wb-state" hx-swap="outerHTML" data-busy="Undoing…">Undo</button><?php endif ?></p>
