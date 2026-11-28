<?php
/**
 * Details, Activity, in two parts (operator, 2026-11-23: the Log is too big for the command center, and it is Activity's
 * other half): What happened (the feasibility warning, the summary, the reviewer's insights for the latest pass, and this
 * search's run events as plain-language lines) and Full log (the engine's own lines, _details_log.tpl.php, loaded when
 * shown: activity-log.js). A run's "Show the log" in the command center opens Full log on that run's lines.
 *
 * A finished search opens with its summary: the entities found, how filled each field is, how
 * many sources are still open, and what could come next.
 *
 * Vars: $datasetId, $events (RunEvent::toArray(), oldest first), $review (?array: insights,
 * suggested_queries, suggested_seeds, notes), $feasibility (reason, '' for none), $competitive
 * (bool), $hasRuns (bool), $reviewError ('' for none), $summary (?array: SearchState::$summary
 * of a finished search). Top-level string vars arrive
 * HTML-escaped from the view layer, so they are printed as they are.
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
// The reviewer's text can come back with markdown; this surface is plain text.
$plain = static function ($s): string {
    $s = is_scalar($s) ? (string) $s : '';
    $s = preg_replace('/`+([^`]*)`+/', '$1', $s);
    $s = preg_replace('/\*\*([^*]+)\*\*|__([^_]+)__/', '$1$2', (string) $s);
    $s = preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', (string) $s);
    $s = preg_replace('/^\s{0,3}(#{1,6}|[-*+]|>)\s+/m', '', (string) $s);
    return trim((string) $s);
};
$insights = array_values(array_filter(array_map($plain, (array) ($review['insights'] ?? []))));
$notes    = $plain($review['notes'] ?? '');
$suggest  = array_values(array_filter(array_map($plain, (array) ($review['suggested_queries'] ?? []))));
$seedTips = array_values(array_filter(array_map($plain, (array) ($review['suggested_seeds'] ?? []))));
// "What happened" in plain sentences, repetition grouped, bookkeeping left out (ActivityFeed); the raw
// events stay in the run's record and in the Log tab.
$lines    = \App\Lib\Harvester\Service\ActivityFeed::lines($events);
$cap      = \App\Lib\Harvester\Service\ActivityFeed::SHOWN;
$earlier  = count($lines) > $cap ? array_slice($lines, 0, count($lines) - $cap) : [];
$latest   = count($lines) > $cap ? array_slice($lines, -$cap) : $lines;
$lineRow  = static function (array $l) use ($h): string {
    $cls = $l['kind'] === 'note' ? ' class="note"' : ($l['kind'] === 'error' ? ' class="err"' : '');
    return '<div' . $cls . '><span class="time">' . \App\Lib\LocalTime::tag((string) $l['ts']) . '</span><span dir="auto">' . $h($l['text']) . '</span></div>';
};
$logBase = '/datasets/' . rawurlencode((string) $datasetId) . '/details/log';
?>
<div class="seg act-switch" role="tablist" aria-label="Activity">
  <button role="tab" type="button" id="act-tab-what" aria-selected="true" aria-controls="act-what" data-act="what">What happened</button>
  <button role="tab" type="button" id="act-tab-log" aria-selected="false" aria-controls="act-log" tabindex="-1" data-act="log">Full log</button>
</div>
<div id="act-what" role="tabpanel" aria-labelledby="act-tab-what">
<?php if ($competitive): ?>
  <p class="msg warn" role="alert">This looks like competitor research. Those sites often block automated visits, so expect fewer rows and a higher cost.</p>
<?php elseif ($feasibility !== ''): ?>
  <p class="msg warn" role="alert" dir="auto"><?= $feasibility ?></p>
<?php endif ?>

<?php if (is_array($summary ?? null)):
  $entities = (int) ($summary['entities'] ?? 0);
  $open = (int) ($summary['open_sources'] ?? 0);
  $walked = count((array) ($summary['sources'] ?? []));
  $detailPages = (int) ($summary['detail_pages'] ?? 0);
  $recipes = (array) ($summary['recipes'] ?? []);
  $recipePages = (int) ($recipes['pages'] ?? 0);
  $recipeChecks = (int) ($recipes['spot_checks'] ?? 0);
?>
<section class="dgroup" aria-labelledby="act-summary">
  <h3 id="act-summary">Summary</h3>
  <p><b><?= number_format($entities) ?></b> <?= $entities === 1 ? 'entity' : 'entities' ?> found<?php if ($walked > 0): ?> from <?= number_format($walked) ?> <?= $walked === 1 ? 'source' : 'sources' ?>, <?= number_format($open) ?> still open<?php endif ?>.<?php if ($detailPages > 0): ?> Read <?= number_format($detailPages) ?> detail <?= $detailPages === 1 ? 'page' : 'pages' ?> for fields the listings don't show.<?php endif ?><?php if ($recipePages > 0): $layouts = (int) ($recipes['layouts'] ?? 0); ?> Read <?= number_format($recipePages) ?> detail <?= $recipePages === 1 ? 'page' : 'pages' ?><?= $layouts > 0 ? ' of ' . number_format($layouts) . ' page ' . ($layouts === 1 ? 'layout' : 'layouts') : '' ?> with learned recipes, with no AI call<?= $recipeChecks > 0 ? '; ' . number_format((int) ($recipes['agreed'] ?? 0)) . ' of ' . number_format($recipeChecks) . ' spot ' . ($recipeChecks === 1 ? 'check' : 'checks') . ' agreed' : '' ?>.<?php endif ?></p>
  <?php if ((array) ($summary['fields'] ?? []) !== []): ?>
    <dl class="kv">
      <?php foreach ((array) $summary['fields'] as $name => $f):
        $total = (int) ($f['total'] ?? 0);
        $filled = (int) ($f['filled'] ?? 0);
      ?>
        <dt><?= $h(\App\Lib\Harvester\Service\Workbook::label((string) $name)) ?></dt>
        <dd><?= number_format($filled) ?> of <?= number_format($total) ?><?= $total > 0 ? ' (' . \App\Lib\Harvester\Service\SearchCopy::percentFilled($filled, $total) . '%)' : '' ?></dd>
      <?php endforeach ?>
    </dl>
  <?php endif ?>
  <?php if ((array) ($summary['next'] ?? []) !== []): ?>
    <ul class="insights">
      <?php foreach ((array) $summary['next'] as $line): ?><li><?= $h($line) ?>.</li><?php endforeach ?>
    </ul>
  <?php endif ?>
  <p class="hint">Settle with what you have, or steer the search and Find more. Sources has each source's numbers.</p>
</section>
<?php endif ?>

<section class="dgroup" aria-labelledby="act-review">
  <h3 id="act-review">Reviewer</h3>
  <?php if ($reviewError !== ''): ?><p class="msg err" role="alert"><?= $reviewError ?></p><?php endif ?>
  <?php if ($insights !== [] || $notes !== ''): ?>
    <ul class="insights">
      <?php foreach ($insights as $line): ?><li dir="auto"><?= $h($line) ?></li><?php endforeach ?>
      <?php if ($insights === []): ?><li dir="auto"><?= $h($notes) ?></li><?php endif ?>
    </ul>
    <?php if ($suggest !== [] || $seedTips !== []): ?>
      <dl class="kv">
        <?php if ($suggest !== []): ?><dt>Try searching</dt><dd dir="auto"><?= $h(implode(', ', array_slice($suggest, 0, 8))) ?></dd><?php endif ?>
        <?php if ($seedTips !== []): ?><dt>Try these pages</dt><dd class="urls"><?php foreach (array_slice($seedTips, 0, 8) as $u): ?><span><?= $h($u) ?></span><?php endforeach ?></dd><?php endif ?>
      </dl>
      <p class="hint">Suggestions from the reviewer. Steer the search or edit keywords in Setup to use them.</p>
    <?php endif ?>
  <?php else: ?>
    <p class="hint">No review of the latest run yet.</p>
  <?php endif ?>
  <?php if ($hasRuns): ?>
    <form class="inline" method="post" action="/datasets/<?= $h(rawurlencode($datasetId)) ?>/review" hx-post="/datasets/<?= $h(rawurlencode($datasetId)) ?>/review" hx-target="#details-pane" hx-swap="innerHTML">
      <button class="btn ghost sm" type="submit" data-busy="Reviewing…">Review the latest run</button>
    </form>
  <?php endif ?>
</section>

<section class="dgroup" aria-labelledby="act-lines">
  <h3 id="act-lines">What happened</h3>
  <?php if ($lines === []): ?>
    <p class="hint">Nothing yet. Updates show up here as the search works.</p>
  <?php else: ?>
    <?php if ($earlier !== []): ?>
    <details class="morelines">
      <summary>Show all <?= number_format(count($lines)) ?> lines</summary>
      <div class="rowlist"><?php foreach ($earlier as $l) { echo $lineRow($l); } ?></div>
    </details>
    <?php endif ?>
    <div class="rowlist"><?php foreach ($latest as $l) { echo $lineRow($l); } ?></div>
    <p class="hint">Plain-language updates. The engine's own lines are in Full log.</p>
  <?php endif ?>
</section>
</div>
<div id="act-log" class="act-log" role="tabpanel" aria-labelledby="act-tab-log" tabindex="-1" data-log-root data-log-url="<?= $h($logBase) ?>" hidden>
  <p class="act-only" data-act-only hidden><span data-act-only-label></span> <button class="textbtn" type="button" data-act-all>Show every run</button></p>
  <div data-act-lines></div>
</div>
