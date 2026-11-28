<?php
/**
 * The planner's note after a run ("Adjusted after run N: ..."), in the command center's feed (operator, 2026-11-23: OK must
 * say when the changes take effect, and Undo must stay until then). Its states:
 * - new: the note, "They apply to run M.", Undo and OK;
 * - kept (OK pressed, run M not started yet): one line "Kept for run M." with its Undo;
 * - undone: "Undone: ..." with OK; applied (run M started) after OK: nothing.
 * OK posts /notices/dismiss, which draws this region again in place (DatasetController::dismissNotice).
 *
 * Included by _state.tpl.php (region 'adjusted') and by dismissNotice, in a scope of its own, with $adj (Workbook::adjusted),
 * $id (the dataset's id, URL-encoded), $h and $oob.
 */
$undo = '/datasets/' . $id . '/adjustments/undo';
$okForm = static function (string $key) use ($id, $h): string {
    $url = '/datasets/' . $id . '/notices/dismiss';
    return '<form class="inline" method="post" action="' . $h($url) . '" hx-post="' . $h($url) . '" hx-target="#wb-adjusted" hx-swap="outerHTML">'
        . '<input type="hidden" name="key" value="' . $h($key) . '"><button class="btn ghost sm" type="submit" data-busy="Saving…">OK</button></form>';
};
$undoForm = '<form class="inline" method="post" action="' . $h($undo) . '" hx-post="' . $h($undo) . '" hx-target="#wb-state" hx-swap="outerHTML"><button class="btn ghost sm" type="submit" data-busy="Undoing…">Undo</button></form>';
$forRun = $adj !== null && empty($adj['applied']) && ($adj['forRun'] ?? null) !== null ? (int) $adj['forRun'] : null;
$state = match (true) {
    $adj === null => 'none',
    !$adj['undone'] && empty($adj['dismissed']) => 'new',
    !$adj['undone'] && $forRun !== null => 'kept',
    $adj['undone'] && empty($adj['dismissed']) => 'undone',
    default => 'none',
};
?>
<div id="wb-adjusted" class="msg info act" role="status"<?= $oob ?><?= $state === 'none' ? ' hidden' : '' ?>>
  <?php if ($state === 'new'):
    // "Adjusted after run 1: added 5 searches (a, b, c, ...)": the head shows, the long list opens on demand.
    $note = (string) $adj['note'];
    $cut = mb_strpos($note, ': ');
    $when = $forRun !== null ? ' They apply to run ' . $forRun . '.' : '';
  ?>
    <?php if ($cut !== false && mb_strlen($note) > 90): ?>
    <details class="adj-note"><summary><?= $h(mb_substr($note, 0, $cut)) ?>.<?= $h($when) ?> <span class="adj-more">See what changed</span></summary><p dir="auto"><?php $rest = rtrim(mb_substr($note, $cut + 2), '.'); ?><?= $h(mb_strtoupper(mb_substr($rest, 0, 1)) . mb_substr($rest, 1) . '.') ?></p></details>
    <?php else: ?>
    <span><?= $h(rtrim($note, '.') . '.' . $when) ?></span>
    <?php endif ?>
    <span class="acts"><?= $undoForm ?><?= $okForm((string) $adj['key']) ?></span>
  <?php elseif ($state === 'kept'): ?>
    <span>Kept for run <?= (int) $forRun ?>.</span>
    <span class="acts"><?= $undoForm ?></span>
  <?php elseif ($state === 'undone'): ?>
    <span>Undone: the search runs as planned from the next run.</span>
    <span class="acts"><?= $okForm((string) $adj['key']) ?></span>
  <?php endif ?>
</div>
