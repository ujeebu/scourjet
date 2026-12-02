<?php
/**
 * Setup, Duplicates: how rows become one row, said plainly. The default (a key ScourJet chose,
 * not the user's) is no strict rule: the matcher decides (EntityResolver). "Treat the same name
 * as one row" makes the name column the user's own key, which merges on its own, with a line on
 * the risk; "Let ScourJet decide" puts the default back. Unique ticks in Columns set a key of
 * several columns. Opened by Review on the workbook's duplicates line (DuplicateCheck), it shows
 * the stored rows that are one entity ($review, _duplicates_preview) to merge or dismiss, and
 * then what was done.
 * Included by _details_setup.tpl.php (shares its variables and helpers).
 */
$schemaNow = array_values((array) ($dataset['schema'] ?? []));
$identity  = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($schemaNow);
$userKey   = !empty($dataset['dedupKeyUserSet']);
$keyCols   = [];
foreach ((array) ($dataset['dedupKey'] ?? []) as $cand) {
    foreach (explode('+', (string) $cand) as $part) { if (trim($part) !== '' && !in_array(trim($part), $keyCols, true)) { $keyCols[] = trim($part); } }
}
// Column names inside a sentence: lower case, an acronym kept ("phone", "URL").
$labelList = static function (array $cols): string {
    $l = array_map(static fn(string $c): string => preg_match('/^\p{Lu}\p{Lu}/u', $t = \App\Lib\Harvester\Service\Workbook::label($c)) ? $t : lcfirst($t), $cols);
    return count($l) > 1 ? implode(', ', array_slice($l, 0, -1)) . ' and ' . end($l) : (string) ($l[0] ?? '');
};
$sameName = $userKey && $identity !== null && $keyCols === [$identity];
?>
<div class="ssec" id="ss-duplicates">
  <h3 class="ssec-h">Duplicates</h3>
  <?= $card('duplicates', 'Duplicates', false) ?>
    <dl class="sum">
      <dt>Rule</dt><dd><?php if (!$userKey || $keyCols === []): ?>ScourJet decides (default)<?php elseif ($sameName): ?>The same <?= $h($labelList([$identity])) ?> is one row (your rule)<?php else: ?>Rows with the same <?= $h($labelList($keyCols)) ?> are one row (your rule)<?php endif ?></dd>
    </dl>
    <?php if (!$userKey || $keyCols === []): ?>
      <p class="hint">Not a strict rule: rows count as one when they share a phone, email or website, or when the name and the place agree. Two rows with the same name can stay apart.</p>
      <?php if ($identity !== null): ?>
      <form class="dup-rule" <?= $hx('/datasets/' . $hid . '/settings') ?>>
        <input type="hidden" name="group" value="duplicates-rule"><input type="hidden" name="dedup_rule" value="name">
        <button class="btn ghost sm" type="submit" data-busy="Saving…">Treat the same name as one row</button>
        <span class="hint">Then rows with the same name always become one row, even two branches or namesakes in different places.</span>
      </form>
      <?php endif ?>
    <?php else: ?>
      <p class="hint">Strict: rows that match on <?= count($keyCols) > 1 ? 'all of these' : 'it' ?> always become one row. <a href="#details=columns">Change the columns in Columns</a> (Unique).</p>
      <form class="dup-rule" <?= $hx('/datasets/' . $hid . '/settings') ?>>
        <input type="hidden" name="group" value="duplicates-rule"><input type="hidden" name="dedup_rule" value="default">
        <button class="btn ghost sm" type="submit" data-busy="Saving…">Let ScourJet decide instead</button>
        <span class="hint">It then merges rows that share a phone, email or website, or whose name and place agree.</span>
      </form>
    <?php endif ?>
    <?= $savedNote('duplicates-rule', $active ? 'The next run merges the rows found so far that match, then searches.' : 'Applies from the next run, to the rows found so far too.') ?>
    <?php if (is_array($review ?? null) || $saved === 'duplicates'): ?>
    <div class="dup-review" id="dup-review">
      <?php if ($saved !== 'duplicates'): ?>
      <?php elseif (($duplicatesDismissed ?? null) !== null): $nd = (int) $duplicatesDismissed; ?>
      <p class="msg ok" role="status"><?= $nd === 1 ? 'Dismissed 1 pair. Its rows stay apart and are not offered again.' : 'Dismissed ' . $nd . ' pairs. Their rows stay apart and are not offered again.' ?></p>
      <?php else: ?>
      <p class="msg ok" role="status"><?= ($duplicatesMerged ?? 0) === 1 ? 'Merged 1 pair of rows.' : 'Merged ' . (int) ($duplicatesMerged ?? 0) . ' pairs of rows.' ?><?= ($duplicatesSkipped ?? 0) > 0 ? ' ' . (int) $duplicatesSkipped . ((int) $duplicatesSkipped === 1 ? ' pair changed since the preview and was left as it is.' : ' pairs changed since the preview and were left as they are.') : '' ?></p>
      <?php endif ?>
      <?php /* After a likely pair's answer, the pairs left to answer (RunService::mergeLikelyPairs, DuplicateCheck::dismiss). */ ?>
      <?php if (is_array($review ?? null)) { (static function (string $datasetId, array $plan): void { include __DIR__ . '/_duplicates_preview.tpl.php'; })($datasetId, $review); } ?>
    </div>
    <?php endif ?>
  </section>
</div>
