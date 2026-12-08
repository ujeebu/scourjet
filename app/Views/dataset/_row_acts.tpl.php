<?php
/**
 * A row's actions, in view with no hover or menu to find them (spec item 22): its ✎ (_row_note: a steering note about the row),
 * Restore (↺) on a cut row, Confirm (✓: the person vouches for it, mark=restore) on a partly confirmed one, Cut (✕, a toggle
 * with aria-pressed) on any row not cut. Each mark posts to
 * /rows/mark and targets #wb-state; workbook.js asks why after a Cut (its reason picker) and opens the note box from ✎, wherever
 * the row is: the results table (_grid_row) or the plan card's first look (_look_row).
 *
 * Available: $h, $row (Workbook::gridRow()), $datasetId, $noteId (the id prefix of the row's ✎: rn- in the table, its own
 * elsewhere, so one row shown twice has two).
 */
$markUrl = '/datasets/' . rawurlencode((string) $datasetId) . '/rows/mark';
$markBtn = static function (string $mark, string $label, string $glyph, ?bool $pressed = null) use ($h, $row, $markUrl): string {
    $vals = json_encode(['ids[]' => (string) $row['id'], 'mark' => $mark]);
    return '<button type="button" title="' . $h($label) . '" aria-label="' . $h($label) . '"'
        . ($pressed !== null ? ' aria-pressed="' . ($pressed ? 'true' : 'false') . '"' : '')
        . ' hx-post="' . $h($markUrl) . '"'
        . " hx-vals='" . $h($vals) . "' hx-target=\"#wb-state\" hx-swap=\"outerHTML\">" . $glyph . '</button>';
};
$review = (string) ($row['state'] ?? 'pending');
?><span class="ra"><?php
    (static function (\Closure $h, string $rowId, string $note, string $idPrefix): void { $oob = false; include __DIR__ . '/_row_note.tpl.php'; })($h, (string) $row['id'], (string) ($row['note'] ?? ''), (string) ($noteId ?? 'rn-')); ?><?=
    $review === 'cut' ? $markBtn('restore', 'Restore', '↺') : (($row['level'] ?? null) === 'partly' ? $markBtn('restore', 'Confirm', '✓') : '') ?><?=
    $review === 'cut' ? '' : $markBtn('cut', 'Cut', '✕', false) ?></span>