<?php
/**
 * The versions of one value (the cell bar's History, the parked refresh_core: Refresh\ValueHistory), newest first: the value,
 * where it was read and when, and how it came (first read, changed or filled by a refresh, restored by a person). The one the
 * row holds now is marked; each other has Restore (workbook.js posts it: MarksController::restoreCell), which puts it back as
 * a version of its own, so a restore is undone the same way.
 *
 * Vars: $versions (ValueHistory::cell: oldest first)
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$v = static fn($x): string => $x === null || $x === '' ? '(empty)' : (is_scalar($x) ? (string) $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$how = ['first' => 'First read', 'changed' => 'Changed by a refresh', 'filled' => 'Filled by a refresh', 'restored' => 'Restored'];
?>
<p class="head">Versions of this value</p>
<?php if ($versions === []): ?>
  <p class="hint">No version kept for this value.</p>
<?php else: ?>
  <ol class="hist-list">
    <?php for ($i = count($versions) - 1; $i >= 0; $i--): $x = $versions[$i]; $cur = !empty($x['current']); ?>
      <li<?= $cur ? ' class="cur"' : '' ?>>
        <span class="hv" dir="auto"><?= $h(mb_substr($v($x['value'] ?? null), 0, 300)) ?></span>
        <small><?= $h($how[$x['kind'] ?? ''] ?? 'Read') ?><?= ($x['host'] ?? '') !== '' ? ' · ' . $h(preg_replace('/^www\./', '', (string) $x['host'])) : '' ?><?php if (($x['at'] ?? '') !== ''): ?> · <?= \App\Lib\LocalTime::tag((string) $x['at'], false, true) ?><?php endif ?></small>
        <?php if ($cur): ?><small class="now">The value now</small><?php else: ?><button type="button" class="btn ghost sm" data-restore="<?= (int) $i ?>">Restore</button><?php endif ?>
      </li>
    <?php endfor ?>
  </ol>
<?php endif ?>
