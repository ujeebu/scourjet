<?php
/**
 * The zero-results card that takes the grid's place (#wb-zero): nothing found yet, with what was tried and why, and Refine
 * search; or a search cancelled before it ran, with Find more. Hidden while the search has rows.
 *
 * Included by _state.tpl.php (region 'zero') in a scope of its own, with its $wb, $h, $oob, $cause (why it ended, in words),
 * $action (one search action's form) and $findMore (Find more's words).
 */
?>
<div id="wb-zero" class="wb-zero"<?= $oob ?><?= $wb['zero'] ? '' : ' hidden' ?>>
  <?php if ($wb['zero']):
    $q = $wb['tried']['queries'];
    $s = $wb['tried']['seeds'];
  ?>
    <?php if (($wb['stopReason'] ?? '') === 'stopped_by_user' && (int) ($wb['passes'] ?? 0) === 0): ?>
    <h3>Cancelled before it ran</h3>
    <p><?= $h($wb['cancelled'] ?? 'Stopped by you before the first run, so nothing was read or spent.') ?> Find more starts it from the same plan.</p>
    <?php else: ?>
    <h3>Nothing found yet</h3>
    <?php foreach (($wb['why'] ?? []) as $why): ?><p class="msg info" role="status" dir="auto"><?= $h($why) ?>.</p><?php endforeach ?>
    <p><?= $cause !== '' ? $h($cause) . '. ' : '' ?><?php if ($q !== [] || $s !== []): ?>We tried <?= count($q) ?> <?= count($q) === 1 ? 'search' : 'searches' ?><?= $s !== [] ? ' and ' . count($s) . ' ' . (count($s) === 1 ? 'site' : 'sites') : '' ?>:<?php endif ?></p>
    <?php if ($q !== [] || $s !== []): ?>
      <ul class="tried">
        <?php foreach (array_slice(array_merge($q, $s), 0, 6) as $t): ?><li dir="auto"><?= $h($t) ?></li><?php endforeach ?>
        <?php if (count($q) + count($s) > 6): ?><li class="hint">and <?= count($q) + count($s) - 6 ?> more</li><?php endif ?>
      </ul>
    <?php endif ?>
    <?php endif ?>
    <div class="crow">
      <?php if (($wb['stopReason'] ?? '') === 'stopped_by_user' && (int) ($wb['passes'] ?? 0) === 0): ?>
      <?= $action('find-more', $findMore, 'btn primary') ?>
      <a class="btn ghost" href="#details=setup">Edit setup</a>
      <?php if (($wb['slotsBusy'] ?? null) !== null): ?><span class="hint slots-busy"><?= $h($wb['slotsBusy']) ?></span><?php endif ?>
      <?php else: ?>
      <button class="btn" type="button" data-steer-open>Refine search</button>
      <a class="btn ghost" href="#details=sources">See sources</a>
      <?php endif ?>
    </div>
  <?php endif ?>
</div>
