<?php
/**
 * One workbook grid row. workbook.js builds the same markup for streamed rows, with
 * textContent only.
 *
 * Row actions post to /rows/mark and target #wb-state: the response carries the counts and
 * this <tr> again out of band (by its id, wrapped in a <template> so the parser keeps it), replaced
 * in place: every row is on the page, and the row views (wb-filters.js) show or hide it.
 * The reason picked after a mark (workbook.js) is posted as codes[rowId] (MarkReason), with any
 * words typed as reasons[rowId]; it shows as the row number's tooltip and in the cell bar.
 * data-code holds the mark's reason code; data-cell-marks (only on a row with a marked cell) per
 * shown cell null or {c: code, v: the value marked, to: where it moved}, which the cell bar names;
 * a marked cell has the class `mk` and shows the marked value struck through (it is out of the row).
 * The Sources count cell (read-only) follows the data cells unless hidden ($row['sources'] null);
 * data-cell-sources holds, per shown cell, the [host, url] pairs behind its value, which the
 * cell bar lists as "host1, host2 (N sources)"; data-cell-flags (only on a row with a flagged
 * value) the flags each shown value was read with, which the cell bar names (a relay number); data-cell-hist (only on a
 * row a refresh changed: refresh_core) per shown cell how many versions of its value are kept, which shows its History.
 * Keep and Cut are in every row, with no hover or menu to find them (spec item 22), each a toggle with aria-pressed: a
 * kept row's ✓ clears it; a cut row's ✕ becomes Restore.
 *
 * Available: $row (Workbook::gridRow()), $n (the spreadsheet row number, optional when $oob),
 * $datasetId, $fresh (bool, optional: play the arrival flash), $oob (bool, optional: render for
 * an out-of-band swap, keeping the row number), $rowHidden (bool, optional: not in the view the
 * page opens on, so it is hidden from the first paint).
 */
$h      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$review = (string) ($row['state'] ?? 'pending');
$oob    = !empty($oob);
$cls    = trim(($review === 'kept' ? 'kept' : ($review === 'cut' ? 'cut' : '')) . (!empty($fresh) ? ' fresh' : ''));
$markUrl = '/datasets/' . rawurlencode((string) $datasetId) . '/rows/mark';
$markBtn = static function (string $mark, string $label, string $glyph, ?bool $pressed = null) use ($h, $row, $markUrl): string {
    $vals = json_encode(['ids[]' => (string) $row['id'], 'mark' => $mark]);
    return '<button type="button" title="' . $h($label) . '" aria-label="' . $h($label) . '"'
        . ($pressed !== null ? ' aria-pressed="' . ($pressed ? 'true' : 'false') . '"' : '')
        . ' hx-post="' . $h($markUrl) . '"'
        . " hx-vals='" . $h($vals) . "' hx-target=\"#wb-state\" hx-swap=\"outerHTML\">" . $glyph . '</button>';
};
?>
<tr id="r-<?= $h($row['id']) ?>"<?= $oob ? ' hx-swap-oob="true"' : '' ?> data-row-id="<?= $h($row['id']) ?>" data-complete="<?= $row['complete'] ? '1' : '0' ?>" data-source-url="<?= $h($row['source_url']) ?>" data-source-host="<?= $h($row['source_host']) ?>" data-cell-sources="<?= $h(json_encode($row['cell_sources'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"<?= !empty($row['cell_flags']) ? ' data-cell-flags="' . $h(json_encode($row['cell_flags'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) . '"' : '' ?><?= ($row['reason'] ?? '') !== '' ? ' data-reason="' . $h($row['reason']) . '"' : '' ?><?= ($row['code'] ?? '') !== '' ? ' data-code="' . $h($row['code']) . '"' : '' ?><?= ($row['check'] ?? '') !== '' ? ' data-check="' . $h($row['check']) . '"' : '' ?><?= !empty($row['cell_marks']) ? ' data-cell-marks="' . $h(json_encode($row['cell_marks'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '"' : '' ?><?= !empty($row['cell_hist']) ? ' data-cell-hist="' . $h(json_encode($row['cell_hist'])) . '"' : '' ?><?= $cls !== '' ? ' class="' . $h($cls) . '"' : '' ?><?= !empty($rowHidden) ? ' hidden' : '' ?>>
  <td class="rh"<?= ($row['reason'] ?? '') !== '' ? ' title="' . $h('Why: ' . $row['reason']) . '"' : '' ?>><?= $oob ? '' : (int) $n ?></td>
  <?php /* Why a cut row was cut, in its own column, shown in the Cut view only (operator, 2026-11-23: the reason was a tooltip). */ ?>
  <td class="why" dir="auto"><?= $row['state'] === 'cut' ? $h($row['reason'] !== '' ? $row['reason'] : 'No reason recorded') : '' ?></td>
  <?php foreach ($row['cells'] as $ci => $v): $mk = $row['cell_marks'][$ci] ?? null; $shown = $mk !== null && $v === '' ? (string) ($mk['v'] ?? '') : $v; ?>
    <?php if ($shown === ''): ?><td class="miss<?= $mk !== null ? ' mk' : '' ?>" aria-label="<?= $mk !== null ? 'missing, marked wrong' : 'missing' ?>"></td><?php else: ?><td dir="auto"<?= $mk !== null ? ' class="mk"' : '' ?> title="<?= $h(($mk !== null ? 'Marked wrong, left out: ' : '') . mb_substr($shown, 0, 500)) ?>"><?= $h($shown) ?></td><?php endif ?>
  <?php endforeach ?>
  <?php if (($row['sources'] ?? null) !== null): ?><td class="nsrc"><?= (int) $row['sources'] ?></td><?php endif ?>
  <?php if ($row['source_host'] === ''): ?><td class="src miss" aria-label="missing"></td><?php else: ?><td class="src" dir="auto"><?= $h($row['source_host']) ?></td><?php endif ?>
  <td class="act"><span class="ra"><?=
    $markBtn($review === 'kept' ? 'clear' : 'keep', 'Keep', '✓', $review === 'kept') ?><?=
    $review === 'cut' ? $markBtn('clear', 'Restore', '↺') : $markBtn('cut', 'Cut', '✕', false) ?></span></td>
</tr>
