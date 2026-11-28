<?php
/**
 * Details, Changes (the parked refresh_core: Refresh\RefreshSessions): what a refresh found, against the rows as it began.
 * One status at a time (Changed, New, Missing, Unconfirmed: wb-changes.js), the rows of it named, a changed value with what it
 * was and is now and where it was read, a row not seen with why; at most CAP rows show, the rest behind "Show more", and a
 * name filter once there are many. Then the sources the refresh could not read, and the other refreshes (the ten newest;
 * one opens in its place). No row is ever removed by a refresh: a missing one stays until the person cuts it.
 *
 * Vars: $set (?array: the change set shown, ChangeSetBuilder), $sets (list of {search, at, by, counts}, newest first),
 * $estimate (RefreshScheduling::estimate), $datasetId
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$cap = 50;
$v = static fn($x): string => $x === null || $x === '' ? '' : (is_scalar($x) ? (string) $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
$n = static fn(int $k, string $one, string $many): string => number_format($k) . ' ' . ($k === 1 ? $one : $many);
$base = '/datasets/' . rawurlencode($datasetId) . '/details/changes';
$e = (array) ($estimate ?? []);
$estimateLine = ($e['pages'] ?? 0) > 0
    ? 'A refresh reads the ' . $n((int) $e['pages'], 'page', 'pages') . ' its rows came from again'
        . ($e['credits'] !== null ? ': about ' . $n((int) $e['credits'], 'credit', 'credits') . (($e['ai_usd'] ?? null) !== null ? ' and $' . number_format((float) $e['ai_usd'], 2) . ' of AI' : '') . ', from its last runs' : '')
        . '. With the search for more, a run stops at its limit of ' . $n((int) $e['cap_credits'], 'credit', 'credits') . '.'
    : '';
$statuses = ['changed' => 'Changed', 'new' => 'New', 'missing' => 'Missing', 'unconfirmed' => 'Unconfirmed'];
?>
<?php if ($set === null): ?>
  <p class="hint">No refresh yet. Find more and scheduled repeats read the sources again, and what changed shows here.</p>
  <?php if ($estimateLine !== ''): ?><p class="hint"><?= $h($estimateLine) ?></p><?php endif ?>
<?php else: ?>
  <?php
    $counts = (array) ($set['counts'] ?? []);
    $rows = array_values(array_filter((array) ($set['rows'] ?? []), static fn($r): bool => is_array($r) && isset($statuses[$r['status'] ?? ''])));
    $first = 'changed';
    foreach (array_keys($statuses) as $s) { if ((int) ($counts[$s] ?? 0) > 0) { $first = $s; break; } }
    $shown = [];
    $by = (string) ($set['by'] ?? '') === 'schedule' ? 'scheduled' : 'Find more';
    // The pages that held rows and were not read as before (the reasons rows are unconfirmed); a page no row came from is left out.
    $unread = array_values(array_filter((array) ($set['sources'] ?? []), static fn($s): bool => is_array($s) && ($s['state'] ?? 'ok') !== 'ok' && (int) ($s['rows_before'] ?? 0) > 0));
  ?>
  <div class="chg" data-changes data-cap="<?= (int) $cap ?>">
    <p class="chg-head"><b>Refresh of <?= \App\Lib\LocalTime::tag((string) ($set['at'] ?? ''), false, true) ?></b>
      <small><?= $h($by . ' · ' . $n((int) ($set['rows_before'] ?? 0), 'row', 'rows') . ' checked · ' . $n((int) ($set['pages_read'] ?? 0), 'page', 'pages') . ' read'
        . (isset($set['credits']) ? ' · ' . $n((int) round((float) $set['credits']), 'credit', 'credits') : '')) ?></small></p>
    <span class="seg chg-views" role="radiogroup" aria-label="Rows of this refresh"><?php foreach ($statuses as $s => $label): $on = $s === $first; ?><button type="button" role="radio" aria-checked="<?= $on ? 'true' : 'false' ?>" tabindex="<?= $on ? '0' : '-1' ?>" data-chg="<?= $s ?>"><?= $label ?> · <?= number_format((int) ($counts[$s] ?? 0)) ?></button><?php endforeach ?></span>
    <?php if (count($rows) > 12): ?>
      <input class="chg-find" type="search" placeholder="Filter by name" aria-label="Filter the rows by name" data-chg-find autocomplete="off">
    <?php endif ?>
    <div class="rowlist chg-rows">
      <?php foreach ($rows as $r): $s = (string) $r['status']; $shown[$s] = ($shown[$s] ?? 0) + 1; $hide = $s !== $first || $shown[$s] > $cap; ?>
        <div data-status="<?= $h($s) ?>" data-name="<?= $h(mb_strtolower((string) ($r['name'] ?? ''))) ?>"<?= $hide ? ' hidden' : '' ?>>
          <span class="t">
            <b dir="auto"><?= $h(($r['name'] ?? '') !== '' ? $r['name'] : 'Unnamed row') ?></b>
            <?php if ($s === 'changed'): foreach ((array) ($r['changes'] ?? []) as $c): ?>
              <small dir="auto"><?= $h($c['field']) ?>: <?php if (($c['kind'] ?? '') === 'filled'): ?>filled, <?= $h($v($c['now'])) ?><?php else: ?><s><?= $h($v($c['was'])) ?></s> → <?= $h($v($c['now'])) ?><?php endif ?><?= ($c['host'] ?? '') !== '' ? ' · ' . $h($c['host']) : '' ?></small>
            <?php endforeach; elseif ($s === 'new'): ?>
              <?php if (($r['host'] ?? '') !== ''): ?><small>Found on <?= $h($r['host']) ?></small><?php endif ?>
            <?php else: ?>
              <small dir="auto"><?= $h((string) ($r['why'] ?? '')) ?><?= ($r['host'] ?? '') !== '' ? ' (' . $h($r['host']) . ')' : '' ?></small>
            <?php endif ?>
          </span>
        </div>
      <?php endforeach ?>
    </div>
    <p class="hint chg-none" data-chg-none<?= (int) ($counts[$first] ?? 0) > 0 ? ' hidden' : '' ?>>Nothing of this kind in this refresh.</p>
    <button class="btn ghost sm" type="button" data-chg-more<?= (int) ($counts[$first] ?? 0) > $cap ? '' : ' hidden' ?>>Show more</button>
    <p class="hint">Missing: its source was read again, whole, and no longer lists it. Unconfirmed: that could not be told this time. A refresh removes no row: cut the ones you no longer want.</p>
    <?php if ($unread !== []): ?>
      <section class="run-group">
        <h3>Not read as before</h3>
        <div class="rowlist">
          <?php foreach (array_slice($unread, 0, 10) as $src): ?>
            <div><span class="t"><b dir="auto"><?= $h((string) ($src['host'] ?? '')) ?></b>
              <small dir="auto"><?= $h(match ((string) ($src['state'] ?? '')) {
                  'failed' => 'Could not be read' . (($src['why'] ?? '') !== '' ? ': ' . \App\Lib\Harvester\Service\Rows::plainError((string) $src['why']) : ''),
                  'suspect' => 'Read, but gave ' . (int) ($src['seen'] ?? 0) . ' of its ' . (int) ($src['rows_before'] ?? 0) . ' rows again',
                  'partial' => 'Not read again to its end',
                  default => 'Not read again',
              }) ?></small></span>
              <span class="time"><?= $h($n((int) ($src['rows_before'] ?? 0), 'row', 'rows')) ?></span></div>
          <?php endforeach ?>
        </div>
      </section>
    <?php endif ?>
    <?php $others = array_values(array_filter($sets, static fn(array $one): bool => $one['search'] !== ($set['search'] ?? null))); ?>
    <?php if ($others !== []): ?>
      <section class="run-group">
        <h3>Other refreshes</h3>
        <div class="rowlist">
          <?php foreach (array_slice($others, 0, 10) as $one): $c = $one['counts']; ?>
            <a class="pass" href="<?= $h($base . '?search=' . rawurlencode($one['search'])) ?>" hx-get="<?= $h($base . '?search=' . rawurlencode($one['search'])) ?>" hx-target="#details-pane" hx-swap="innerHTML">
              <span class="t"><b><?= \App\Lib\LocalTime::tag($one['at'], false, true) ?></b><small><?= $h($one['by'] === 'schedule' ? 'Scheduled' : 'Find more') ?></small></span>
              <span class="time"><?= $h(implode(' · ', array_filter([
                  (int) ($c['changed'] ?? 0) > 0 ? number_format((int) $c['changed']) . ' changed' : '', (int) ($c['new'] ?? 0) > 0 ? number_format((int) $c['new']) . ' new' : '',
                  (int) ($c['missing'] ?? 0) > 0 ? number_format((int) $c['missing']) . ' missing' : '', (int) ($c['unconfirmed'] ?? 0) > 0 ? number_format((int) $c['unconfirmed']) . ' unconfirmed' : '',
              ])) ?: 'no change') ?></span>
            </a>
          <?php endforeach ?>
        </div>
      </section>
    <?php endif ?>
    <?php if ($estimateLine !== ''): ?><p class="hint"><?= $h($estimateLine) ?></p><?php endif ?>
  </div>
<?php endif ?>
