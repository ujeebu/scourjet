<?php
/**
 * Details, Columns: first "Add a column" and "Hidden columns", always (spec item 21: the one way to add a column, with /add;
 * _column_menu.tpl.php, mode 'add'), then the schema editor (field, type, role, validation and its argument, Unique,
 * Required) and the duplicate-key preview. Full edits (remove/rename/retype) only before the first run; after that,
 * validation, Unique and Required. Applies from the next pass. Saving swaps this pane in place (HTMX) and works without
 * JS (302 back to the open sheet).
 *
 * Vars: $datasetId, $ds (the Dataset, for the column menu), $dataset (Dataset::toArray()), $hasRuns, $active, $saved, $dedupLine
 * (duplicate-key preview), $errors (columns: a message, or ['html' => ...] for the content check's refusal; $dataset is then
 * the columns as typed). Top-level string vars arrive HTML-escaped from the view layer.
 */
$h    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$hid  = $h(rawurlencode($datasetId));
$savedNote = static function (string $group) use ($saved, $active): string {
    if ($saved !== $group) { return ''; }
    return '<p class="msg ok" role="status">Saved. Applies from the next run.</p>';
};
$hx   = static fn(string $action): string => 'method="post" action="' . $action . '" hx-post="' . $action . '" hx-target="#details-pane" hx-swap="innerHTML"';
$schema = array_values((array) ($dataset['schema'] ?? []));
$lock   = $hasRuns ? ' disabled' : '';
$types  = ['string', 'phone', 'email', 'url', 'number', 'date'];
$roles  = ['identity', 'contact', 'value', 'meta'];
// validation id => label; 'phone' and 'geo' take an argument (country ISO2 / city).
$valKinds = ['' => 'No check', 'phone' => 'Phone (country)', 'email' => 'Email', 'url' => 'URL', 'price' => 'Price', 'date' => 'Date', 'geo' => 'Place (city)'];
$argHint  = ['phone' => 'Country code, e.g. DE', 'geo' => 'City, e.g. Berlin'];
$isoCodes = ['MA', 'FR', 'US', 'GB', 'DE', 'ES', 'IT', 'NL', 'BE', 'CH', 'CA', 'AE', 'SA', 'EG', 'TN', 'DZ'];
// The duplicate key's member fields ("a+b" is a composite key) pre-tick their Unique box.
$uniq = [];
foreach ((array) ($dataset['dedupKey'] ?? []) as $cand) {
    foreach (explode('+', (string) $cand) as $part) { if (trim($part) !== '') { $uniq[trim($part)] = true; } }
}
$split = static function ($v): array {
    $v = trim((string) $v);
    if ($v === '') { return ['', '']; }
    $p = explode(':', $v, 2);
    return [$p[0], $p[1] ?? ''];
};
?>
<?php (static function (\App\Lib\Harvester\Domain\Dataset $ds, bool $hasRuns): void { $mode = 'add'; include __DIR__ . '/_column_menu.tpl.php'; })($ds, (bool) $hasRuns); ?>
<section class="sgroup" aria-labelledby="sg-columns">
  <h3 id="sg-columns" class="sr-only">Columns</h3>
  <form class="sform" id="setup-columns" data-dedup-url="/datasets/<?= $hid ?>/dedup-preview" <?= $hx('/datasets/' . $hid . '/schema') ?>>
    <datalist id="setup-iso2"><?php foreach ($isoCodes as $c): ?><option value="<?= $c ?>"></option><?php endforeach ?></datalist>
    <div class="cols" data-cols>
      <?php foreach ($schema as $i => $f):
        [$vk, $va] = $split($f['validator'] ?? null);
        $fname = (string) ($f['name'] ?? '');
      ?>
        <fieldset class="col" data-col>
          <legend class="sr-only">Column <?= $i + 1 ?></legend>
          <div class="col-row">
            <label class="field grow"><span>Name</span><input type="text" name="schema[<?= $i ?>][name]" value="<?= $h($fname) ?>" placeholder="field_name"<?= $lock ?>></label>
            <label class="field"><span>Type</span><select name="schema[<?= $i ?>][type]"<?= $lock ?>><?php foreach ($types as $t): ?><option value="<?= $t ?>"<?= ($f['type'] ?? 'string') === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach ?></select></label>
            <label class="field"><span>Role</span><select name="schema[<?= $i ?>][role]"<?= $lock ?>><?php foreach ($roles as $r): ?><option value="<?= $r ?>"<?= ($f['role'] ?? 'value') === $r ? ' selected' : '' ?>><?= $r ?></option><?php endforeach ?></select></label>
          </div>
          <div class="col-row">
            <label class="field"><span>Check</span><select name="schema[<?= $i ?>][validation]" data-val-kind><?php foreach ($valKinds as $vid => $vl): ?><option value="<?= $vid ?>"<?= $vk === $vid ? ' selected' : '' ?>><?= $h($vl) ?></option><?php endforeach ?></select></label>
            <label class="field grow" data-val-arg<?= in_array($vk, ['phone', 'geo'], true) ? '' : ' hidden' ?>><span>For</span><input type="text" name="schema[<?= $i ?>][validation_arg]" value="<?= $h($va) ?>" placeholder="<?= $h($argHint[$vk] ?? '') ?>"<?= $vk === 'phone' ? ' list="setup-iso2"' : '' ?>></label>
          </div>
          <div class="col-row checks">
            <label><input type="checkbox" class="uniq" name="schema[<?= $i ?>][unique]" value="1"<?= isset($uniq[$fname]) ? ' checked' : '' ?>> Unique</label>
            <label><input type="checkbox" name="schema[<?= $i ?>][required]" value="1"<?= !empty($f['required']) ? ' checked' : '' ?>> Required</label>
            <?php if (!$hasRuns): ?><span class="grow"></span><button class="textbtn" type="button" data-col-remove>Remove</button><?php endif ?>
          </div>
        </fieldset>
      <?php endforeach ?>
    </div>
    <p class="hint" id="dedup-preview" aria-live="polite"><?= $dedupLine /* already escaped */ ?></p>
    <p class="hint">Rows that match on every Unique column count as the same row.<?= $hasRuns ? ' Names and types are fixed once rows exist.' : '' ?></p>
    <?php if (is_array($errors['columns'] ?? null)): /* the content check's refusal: its HTML (RefusalCopy), the columns as typed kept above */ ?>
      <?= (string) ($errors['columns']['html'] ?? '') ?>
    <?php elseif (isset($errors['columns'])): ?>
      <p class="msg err field" role="alert"><?= $h($errors['columns']) ?></p>
    <?php endif ?>
    <div class="factions">
      <button class="btn sm" type="submit" data-busy="Saving…">Save columns</button>
      <span class="hint">Applies from the next run.</span>
    </div>
    <?= $savedNote('columns') ?>
  </form>
</section>
