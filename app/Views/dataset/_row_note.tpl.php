<?php
/**
 * A row's ✎ (a pencil icon): a steering note about the row (RowNotes). workbook.js opens the note box from it and builds the
 * same button for the rows the stream brings (noteButton). Pressed (filled) while the row has a note, whose words it
 * holds in data-note (the box opens on them) and shows as its tooltip. Its id lets an answer that changed the note put it
 * back out of band (DatasetController::steer with row=, NotesController::delete) without touching the row: an open box stays.
 *
 * Available: $h, $rowId, $note (the person's words, '' for none), $oob (bool: rendered for an out-of-band swap), $idPrefix
 * (optional: its id's prefix, rn- in the table; the plan card's first look shows the row's ✎ under its own).
 */
$label = 'Note about this row';
$idPrefix = (string) ($idPrefix ?? 'rn-');
?>
<button type="button" id="<?= $h($idPrefix . $rowId) ?>" class="rnote" data-row-note<?= !empty($oob) ? ' hx-swap-oob="true"' : '' ?> aria-label="<?= $h($label) ?>" title="<?= $h($note !== '' ? $note : $label) ?>" aria-pressed="<?= $note !== '' ? 'true' : 'false' ?>"<?= $note !== '' ? ' data-note="' . $h($note) . '"' : '' ?>><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.6 2.9a1.7 1.7 0 0 1 2.5 2.5L5.6 12.9l-3.1.6.6-3.1z"/><path d="m9.4 4.1 2.5 2.5"/></svg></button>
