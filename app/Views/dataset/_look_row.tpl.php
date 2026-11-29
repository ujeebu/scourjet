<?php
/**
 * One row of the plan card's first look (Service\FirstLook): the row's values in the request's columns, its name on a line of
 * its own and its other filled values under it, two lines at most (each named for screen readers, all whole in the tooltip),
 * then its actions as in the table (_row_acts: ✎, Cut or Restore), so a Cut asks why with the table's picker and ✎ opens the
 * table's note box (workbook.js). A cut row is struck through, its reason in its tooltip. Its ids are its own (pcs-<row id>, its
 * ✎ pcsn-<row id>): the same row in the table keeps its; a mark's answer puts this one back out of band too (MarksController), a
 * note's answer its ✎ (DatasetViews).
 *
 * Available: $row (Workbook::gridRow()), $labels (the shown columns' labels, in its cells' order), $datasetId, $oob (bool,
 * optional: rendered for an out-of-band swap).
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cut = ($row['state'] ?? '') === 'cut';
$reason = (string) ($row['reason'] ?? '');
$labels = array_values((array) ($labels ?? []));
// Its name (the first column), then its other values that are filled, each with its column's label.
$name = (string) ($row['cells'][0] ?? '');
$values = [];
foreach (array_slice((array) $row['cells'], 1, null, true) as $i => $v) {
    if ((string) $v !== '') { $values[] = [(string) ($labels[$i] ?? ''), (string) $v]; }
}
$said = array_map(static fn(array $lv): string => ($lv[0] !== '' ? $lv[0] . ': ' : '') . $lv[1], $values);
?>
<tr id="pcs-<?= $h($row['id']) ?>" data-row-id="<?= $h($row['id']) ?>"<?= $cut ? ' class="cut"' : '' ?><?= !empty($oob) ? ' hx-swap-oob="true"' : '' ?><?= $cut ? ' title="' . $h(str_starts_with($reason, 'Cut ') ? $reason : 'Cut' . ($reason !== '' ? ': ' . $reason : '')) . '"' : '' ?>>
  <td class="pcs-name" dir="auto"><?= $h($name) ?></td>
  <td class="pcs-v"<?= $said !== [] ? ' title="' . $h(mb_substr(implode(' · ', $said), 0, 600)) . '"' : '' ?>><?php foreach ($values as $k => [$label, $v]): ?><?= $k > 0 ? '<span class="pcs-sep" aria-hidden="true"> · </span>' : '' ?><span dir="auto"><?php if ($label !== ''): ?><span class="sr-only"><?= $h($label) ?>: </span><?php endif ?><?= $h($v) ?></span><?php endforeach ?></td>
  <td class="act"><?php (static function (\Closure $h, array $row, string $datasetId): void { $noteId = 'pcsn-'; include __DIR__ . '/_row_acts.tpl.php'; })($h, $row, (string) $datasetId); ?></td>
</tr>
