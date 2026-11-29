<?php
/**
 * The workbook's column menus. One form (rename, type, check and its argument, Unique, hide,
 * remove) posts to /datasets/{id}/schema with column_menu=save|add|hide|show|remove, and
 * the server answers with the header rows again.
 *
 * $mode = 'head': the grid's two header rows (spreadsheet letters, then the field names, each
 *                 name a button that opens its column's menu), and in their corner, above the
 *                 row numbers, the Select toggle (workbook.js: a checkbox per row for the bulk
 *                 marks). Also the response to a post.
 * $mode = 'add':  the Columns pane's two sections (spec item 21: adding a column is the command
 *                 center's, never the workbook's): "Add a column", the same form, empty, and
 *                 "Hidden columns", each with Show (a line when none is). Plain forms, marked
 *                 data-col-pane: wb-add-column.js posts them to the table's header while the page
 *                 has one, and a search with no table posts and comes back.
 * $mode = 'cols': the toolbar's "Columns" visibility menu (small screens): every column as a
 *                 toggle (aria-pressed = shown) posting hide or show. Columns are never hidden
 *                 for lack of room; the user chooses here.
 *
 * Available: $ds (Dataset), $mode, $hasRuns (bool: names and types are fixed once rows exist),
 * $plain (bool, optional: no grid on the page, so forms post and redirect instead of swapping).
 */
use App\Lib\Harvester\Service\Workbook;

$h      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id     = rawurlencode((string) $ds->id);
$url    = '/datasets/' . $id . '/schema';
$fields = array_values(array_filter($ds->schema, static fn($f): bool => trim((string) ($f['name'] ?? '')) !== ''));
$hidden = Workbook::hidden($ds);
$sourcesOn = !Workbook::sourcesHidden($ds);   // the read-only Sources count column: hide/show only
$types  = ['string' => 'Text', 'phone' => 'Phone', 'email' => 'Email', 'url' => 'Link', 'number' => 'Number', 'date' => 'Date'];
$checks = ['' => 'No check', 'phone' => 'Phone (country)', 'email' => 'Email', 'url' => 'URL', 'price' => 'Price', 'date' => 'Date', 'geo' => 'Place (city)'];
$argHint = ['phone' => 'Country code, e.g. DE', 'geo' => 'City, e.g. Berlin'];
$uniq = [];
foreach ((array) $ds->dedupKey as $cand) {
    foreach (explode('+', (string) $cand) as $part) { if (trim($part) !== '') { $uniq[trim($part)] = true; } }
}
// Without a grid (the zero-results card) there is no header to swap: post and redirect back. The pane's forms are plain
// until wb-add-column.js finds the header to post them to.
$hx = 'method="post" action="' . $h($url) . '"' . ($mode === 'add' ? ' data-col-pane' : (!empty($plain) ? '' : ' hx-post="' . $h($url) . '" hx-target="#wb-head" hx-swap="innerHTML"'));

// Index of a field within the full schema (hidden ones included), which is what `col` posts.
$schemaIndex = static function (string $name) use ($ds): int {
    foreach (array_values($ds->schema) as $i => $f) { if (($f['name'] ?? null) === $name) { return $i; } }
    return -1;
};

/** The form body for one column ($i = schema index) or a new one ($i = null). */
$form = static function (?int $i, array $f) use ($h, $hx, $types, $checks, $argHint, $uniq, $hasRuns): void {
    $name = (string) ($f['name'] ?? '');
    $vp   = explode(':', (string) ($f['validator'] ?? ''), 2);
    $vk   = $vp[0];
    $va   = $vp[1] ?? '';
    $lock = $i !== null && $hasRuns;
    ?>
    <form class="cmform" <?= $hx ?>>
      <?php if ($i !== null): ?><input type="hidden" name="col" value="<?= (int) $i ?>"><?php endif ?>
      <label class="field"><span>Name</span><input type="text" name="name" value="<?= $h($name) ?>" maxlength="60" autocomplete="off"<?= $lock ? ' disabled' : ' required' ?>></label>
      <label class="field"><span>Type</span><select name="type"<?= $lock ? ' disabled' : '' ?>><?php foreach ($types as $t => $tl): ?><option value="<?= $t ?>"<?= ($f['type'] ?? 'string') === $t ? ' selected' : '' ?>><?= $h($tl) ?></option><?php endforeach ?></select></label>
      <?php if ($lock): ?><p class="hint">Name and type are fixed once rows exist.</p><?php endif ?>
      <label class="field"><span>Check</span><select name="validation" data-val-kind><?php foreach ($checks as $c => $cl): ?><option value="<?= $c ?>"<?= $vk === $c ? ' selected' : '' ?>><?= $h($cl) ?></option><?php endforeach ?></select></label>
      <label class="field" data-val-arg<?= in_array($vk, ['phone', 'geo'], true) ? '' : ' hidden' ?>><span>For</span><input type="text" name="validation_arg" value="<?= $h($va) ?>" placeholder="<?= $h($argHint[$vk] ?? '') ?>" autocomplete="off"></label>
      <label class="chk"><input type="checkbox" name="unique" value="1"<?= isset($uniq[$name]) ? ' checked' : '' ?>> Unique <small>rows that match on every Unique column are the same row</small></label>
      <?php if ($i === null): ?>
        <p class="hint">Fills from the next run</p>
        <div class="cmact"><button class="btn sm" type="submit" name="column_menu" value="add" data-busy="Adding…">Add column</button></div>
      <?php else: ?>
        <div class="cmact">
          <button class="btn sm" type="submit" name="column_menu" value="save" data-busy="Saving…">Save</button>
          <button class="btn ghost sm" type="submit" name="column_menu" value="hide" formnovalidate>Hide</button>
          <span class="grow"></span>
          <details class="rm"><summary class="textbtn">Remove</summary>
            <div class="rmbox"><p>Remove <?= $h(Workbook::label($name)) ?>? Its values stay stored but no longer show.</p>
              <?php if (isset($uniq[$name])): ?><p>This column is part of the duplicate rule; removing it changes which rows count as duplicates.</p><?php endif ?>
              <button class="btn sm" type="submit" name="column_menu" value="remove" formnovalidate data-busy="Removing…">Remove column</button></div>
          </details>
        </div>
      <?php endif ?>
    </form>
    <?php
};
?>
<?php if ($mode === 'head'): ?>
<?php $shown = array_values(array_filter($fields, static fn($f): bool => !in_array($f['name'], $hidden, true))); ?>
<?php $lettered = count($shown) + ($sourcesOn ? 1 : 0); ?>
<tr class="letters" data-sig="<?= $h(Workbook::headSig($ds)) ?>"><th class="rh corner"><span class="sr-only">Row</span><button class="selmode" type="button" data-select-mode aria-pressed="false" aria-label="Select rows" title="Select rows"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2.5" y="2.5" width="11" height="11" rx="2.5"/><path d="m5.4 8.2 1.8 1.8 3.4-3.8"/></svg></button></th><th class="why" aria-hidden="true"></th>
  <?php for ($i = 0; $i <= $lettered; $i++): ?>
  <th<?= $i === $lettered ? ' class="src"' : ($sourcesOn && $i === count($shown) ? ' class="nsrc"' : '') ?>><?= Workbook::letter($i) ?></th>
  <?php endfor ?>
  <th><span class="sr-only">Actions</span></th></tr>
<tr class="names"><th class="rh">1</th><th class="why" scope="col">Why it was cut</th>
  <?php foreach ($shown as $f): $i = $schemaIndex($f['name']); $label = Workbook::label($f['name']); ?>
  <th dir="auto" data-col="<?= $h($f['name']) ?>" data-type="<?= $h(strtolower((string) ($f['type'] ?? 'string'))) ?>">
    <button class="hd" type="button" data-menu data-menu-target="#cm-<?= $i ?>" aria-haspopup="true" aria-expanded="false"><span class="hdn"><?= $h($label) ?></span><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4 6 4 4 4-4"/></svg></button>
    <div class="menu cm" id="cm-<?= $i ?>" role="group" aria-label="<?= $h($label) ?> column" hidden><?php $form($i, $f) ?></div>
  </th>
  <?php endforeach ?>
  <?php if ($sourcesOn): ?>
  <th class="nsrc">
    <button class="hd" type="button" data-menu data-menu-target="#cm-sources" aria-haspopup="true" aria-expanded="false"><span class="hdn">Sources</span><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4 6 4 4 4-4"/></svg></button>
    <div class="menu cm" id="cm-sources" role="group" aria-label="Sources column" hidden>
      <form class="cmform" <?= $hx ?>><input type="hidden" name="col" value="sources">
        <p class="hint">How many listings each row was found on. Filled by the search; read-only.</p>
        <div class="cmact"><button class="btn ghost sm" type="submit" name="column_menu" value="hide">Hide</button></div>
      </form>
    </div>
  </th>
  <?php endif ?>
  <th class="src">Source</th><th><span class="sr-only">Row actions</span></th></tr>
<?php elseif ($mode === 'cols'): ?>
<span class="mw colsmw">
  <button class="btn ghost sm" type="button" data-menu data-menu-target="#cols-menu" aria-haspopup="true" aria-expanded="false">Columns</button>
  <div class="menu colsmenu" id="cols-menu" role="group" aria-label="Show columns" hidden>
    <p class="head">Show columns</p>
    <?php foreach ($fields as $f): $on = !in_array($f['name'], $hidden, true); ?>
      <form class="cmshow" <?= $hx ?>><input type="hidden" name="col" value="<?= $schemaIndex($f['name']) ?>"><button type="submit" name="column_menu" value="<?= $on ? 'hide' : 'show' ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>"><?= $h(Workbook::label($f['name'])) ?></button></form>
    <?php endforeach ?>
    <form class="cmshow" <?= $hx ?>><input type="hidden" name="col" value="sources"><button type="submit" name="column_menu" value="<?= $sourcesOn ? 'hide' : 'show' ?>" aria-pressed="<?= $sourcesOn ? 'true' : 'false' ?>">Sources</button></form>
    <p class="hint">Source always shows.</p>
    <hr>
    <a href="#details=columns" data-details="columns">Edit all columns</a>
  </div>
</span>
<?php elseif ($mode === 'add'): ?>
<div class="cc-colpane">
  <section class="sgroup" aria-labelledby="cp-add">
    <h3 id="cp-add">Add a column</h3>
    <?php $form(null, []) ?>
  </section>
  <section class="sgroup" aria-labelledby="cp-hidden" data-col-hidden>
    <h3 id="cp-hidden">Hidden columns</h3>
    <?php if ($hidden === [] && $sourcesOn): ?>
      <p class="hint">No hidden columns. A column's menu in the table's header hides it.</p>
    <?php else: ?>
      <div class="cc-colpane__shown" data-col-show>
        <?php foreach ($hidden as $n): ?>
          <form class="cmshow" <?= $hx ?>><input type="hidden" name="col" value="<?= $schemaIndex($n) ?>"><button class="btn ghost sm" type="submit" name="column_menu" value="show" data-busy="Showing…">Show <?= $h(Workbook::label($n)) ?></button></form>
        <?php endforeach ?>
        <?php if (!$sourcesOn): ?>
          <form class="cmshow" <?= $hx ?>><input type="hidden" name="col" value="sources"><button class="btn ghost sm" type="submit" name="column_menu" value="show" data-busy="Showing…">Show Sources</button></form>
        <?php endif ?>
      </div>
    <?php endif ?>
  </section>
</div>
<?php endif ?>