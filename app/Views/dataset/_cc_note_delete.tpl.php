<?php
/**
 * "Delete note" on a note in the command center's feed (NoteDeletion): it asks first (sj.js's confirm: data-confirm), then
 * posts by HTMX, the answer's line added to the feed (cc-note-delete.js then has the feed drawn again from the server). A
 * plain form without scripts: the page comes back. Its name says which note.
 *
 * Vars: $h, $datasetId, $noteId, $text (the note's words)
 */
$N = \App\Lib\Harvester\Service\NoteDeletion::class;
$url = '/datasets/' . rawurlencode($datasetId) . '/notes/' . rawurlencode($noteId) . '/delete';
?>
<form class="cc-note-del" method="post" action="<?= $h($url) ?>" hx-post="<?= $h($url) ?>" hx-target="#cc-feed" hx-swap="beforeend" data-note-delete data-confirm="<?= $h($N::CONFIRM) ?>" data-confirm-title="<?= $h($N::CONFIRM_TITLE) ?>" data-confirm-ok="<?= $h($N::CONFIRM_OK) ?>" data-confirm-cancel="<?= $h($N::CONFIRM_CANCEL) ?>" data-confirm-variant="danger"><button class="textbtn" type="submit" aria-label="<?= $h($N::label($text)) ?>" data-busy="Deleting…"><?= $h($N::BUTTON) ?></button></form>
