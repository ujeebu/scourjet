<?php
/**
 * Setup, Duplicates: the pairs Review on the workbook's duplicates line shows (RunService::rematch as a dry run, made when
 * it opens). Each pair is two stored rows the resolver now finds to be one entity, with what matched; the form merges them
 * all, or dismisses them all (answer=dismiss: they stay apart and are never offered again). Then the rows that may be one
 * entity although the rules keep them apart ($plan['likely'], LikelyDuplicates: one website, one street address), each
 * pair with its own Merge and Keep apart (kind=likely). Nothing has changed yet.
 *
 * Vars: $datasetId (HTML-escaped by the view layer), $plan (the dry run's result, with its likely pairs).
 */
$h      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$hid    = $h(rawurlencode(html_entity_decode((string) $datasetId, ENT_QUOTES, 'UTF-8')));
$merges = (array) ($plan['merges'] ?? []);
$likely = array_values(array_filter((array) ($plan['likely'] ?? []), 'is_array'));
$apart  = count((array) ($plan['kept_apart'] ?? []));
$shown  = array_slice($merges, 0, 50);
$side   = static fn(string $name, array $hosts): string => $h($name !== '' ? $name : '(no name)') . ' <span class="muted">' . $h(implode(', ', $hosts)) . '</span>';
// The keys that agree, as the person reads them: a Maps place's id is "the same Maps place" (Entity\MapsPlace).
$keys   = static fn(array $keys): array => array_values(array_unique(array_map(static fn($k): string => str_starts_with((string) $k, 'place ') ? 'the same Maps place' : (string) $k, $keys)));
?>
<?php if ($merges === [] && $likely === []): ?>
  <p class="msg info" role="status">No duplicates found among the stored rows.<?= $apart > 0 ? ' ' . $apart . ' ' . ($apart === 1 ? 'pair stays' : 'pairs stay') . ' apart because of your Cut and Restore marks.' : '' ?></p>
<?php elseif ($merges !== []): ?>
  <p class="msg info" role="status"><?= count($merges) === 1 ? '1 pair of rows is' : count($merges) . ' pairs of rows are' ?> one entity: <?= (int) ($plan['rows_before'] ?? 0) ?> rows would become <?= (int) ($plan['rows_after'] ?? 0) ?>. Nothing has changed yet.</p>
  <ul class="dup-list">
    <?php foreach ($shown as $m): ?>
      <li>
        <?= $side((string) ($m['identities'][0] ?? ''), (array) ($m['hosts'][0] ?? [])) ?>
        <br>+ <?= $side((string) ($m['identities'][1] ?? ''), (array) ($m['hosts'][1] ?? [])) ?>
        <br><span class="muted">Matched on <?= $h($m['keys'] !== [] ? implode(', ', $keys((array) $m['keys'])) : (['identity' => 'the name and place', 'name' => 'the name and another detail', 'code' => 'a model code and another detail', 'own_page' => 'the same name and the same profile link', 'own_name' => 'the same name, whose own website the rows show', 'address' => 'the same name at the same street address', 'place_name' => 'the same name in the same place, its kind\'s words left out', 'name_alone' => 'the only row of that name, the other giving nothing but the name'][$m['via']] ?? 'the same values')) ?><?php if (array_merge(...array_map('array_values', (array) $m['locality'])) !== []): ?>, place <?= $h(implode(' / ', array_map(static fn($l) => implode(' ', (array) $l) ?: '?', (array) $m['locality']))) ?><?php endif ?></span>
      </li>
    <?php endforeach ?>
  </ul>
  <?php if (count($merges) > count($shown)): ?><p class="hint">And <?= count($merges) - count($shown) ?> more.</p><?php endif ?>
  <form class="sform" method="post" action="/datasets/<?= $hid ?>/duplicates" hx-post="/datasets/<?= $hid ?>/duplicates" hx-target="#details-pane" hx-swap="innerHTML">
    <?php foreach ($merges as $m): ?><input type="hidden" name="pairs[]" value="<?= $h($m['keep'] . ':' . $m['merged']) ?>"><?php endforeach ?>
    <div class="factions">
      <button class="btn sm" type="submit" name="answer" value="merge" data-busy="Merging…">Merge <?= count($merges) === 1 ? 'this pair' : 'these ' . count($merges) . ' pairs' ?></button>
      <button class="btn ghost sm" type="submit" name="answer" value="dismiss" data-busy="Dismissing…">Dismiss</button>
    </div>
    <p class="hint">Merging keeps every value, and a row you restored stays the one shown. Dismissed rows stay apart for good.</p>
  </form>
<?php endif ?>
<?php if ($likely !== []): $nl = count($likely); ?>
  <p class="msg info" role="status"><?= $nl === 1 ? '1 pair of rows may be one entity' : $nl . ' pairs of rows may be one entity' ?>. Each stays two rows unless you merge it.</p>
  <ul class="dup-list">
    <?php foreach (array_slice($likely, 0, 50) as $l): ?>
      <li>
        <?= $side((string) ($l['identities'][0] ?? ''), (array) ($l['hosts'][0] ?? [])) ?>
        <br>+ <?= $side((string) ($l['identities'][1] ?? ''), (array) ($l['hosts'][1] ?? [])) ?>
        <br><span class="muted"><?= $h(($l['why'] ?? '') === \App\Lib\Harvester\Service\LikelyDuplicates::WEBSITE ? 'The same website: ' : 'The same street address: ') ?><span dir="auto"><?= $h((string) ($l['value'] ?? '')) ?></span></span>
        <form class="factions dup-one" method="post" action="/datasets/<?= $hid ?>/duplicates" hx-post="/datasets/<?= $hid ?>/duplicates" hx-target="#details-pane" hx-swap="innerHTML">
          <input type="hidden" name="kind" value="likely"><input type="hidden" name="pairs[]" value="<?= $h($l['a'] . ':' . $l['b']) ?>">
          <button class="btn sm" type="submit" name="answer" value="merge" data-busy="Merging…">Merge</button>
          <button class="btn ghost sm" type="submit" name="answer" value="dismiss" data-busy="Keeping apart…">Keep apart</button>
        </form>
      </li>
    <?php endforeach ?>
  </ul>
  <?php if ($nl > 50): ?><p class="hint">And <?= $nl - 50 ?> more.</p><?php endif ?>
<?php endif ?>
