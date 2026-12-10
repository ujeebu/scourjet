<?php
/**
 * Details, Plan: the plan card (spec 6.1). Before anything is searched, the questions the search waits on, on a card of their
 * own in the request's language (QuestionCard): each its options, its best guess first and marked, and an "Other" box; one
 * Continue, and "Use your best guesses". Then, while the search waits for its OK ("Before we start"):
 * what the search will do, What (one row, what it assumed and what the person chose, columns, where, how many) and How (its sources, each with the tool that runs it
 * and why it was picked; the sites it skips; how it reads, as this install is configured; keep), each line changed in
 * place (the pencil or the line opens a small control on it; a cross removes a source or a chip), the cost and Proceed. A
 * change in the person's words goes in the composer below (it plans again with it before the first run). Outside the
 * review, "The plan" as it stands, read only.
 *
 * A line the last change touched is highlighted (.changed). Each form posts to /datasets/{id}/plan-card/{part}
 * (PlanCardController) and HTMX puts the card back in place; Proceed and the question's answers post to the
 * search's own actions (/search/approve, /search/answer). details.js opens and closes the line editors.
 *
 * On a new search's first run the card offers "Look first" beside Proceed (FirstLook: /search/look, secondary, its limits said
 * under it); taken, it approves nothing: while it runs the card is read only, "Taking a first look…" with a spinner, Proceed off
 * until it ends and "Skip the look" beside it (/search/skip-look); once it ended its rows show under "A first look" (_look_row:
 * each with Cut and its ✎, as in the table), and Proceed starts the run, which keeps them. A look the account cannot cover is
 * refused and said (a toast), and Proceed works as without one.
 *
 * Vars: $card (PlanCard::build), $datasetId, $changed (line keys), $error, $said (one message each, '' for none),
 * $open (the part whose editor opens: a refused change keeps it open), $since (the changes applied for the next run, as
 * lines: "Changed since the last plan", PlanCardController::inline; [] for none), $oob (put back out of band). After the content check refused a change:
 * $errorHtml (RefusalCopy's message with its links) and $typed (the open part's fields as typed, shown again);
 * $answerRefused (typed, html) for an answer to the question it refused.
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = rawurlencode((string) $datasetId);
$base = '/datasets/' . $id . '/plan-card/';
$typed = (array) ($typed ?? []);
$open = (string) ($open ?? '');
// A field's value: as typed when the content check refused its part's change (that part's editor is open), else the card's.
$tv = static fn(string $part, string $k, string $card) => $open === $part && is_string($typed[$k] ?? null) ? $typed[$k] : $card;
$answerRefused = is_array($answerRefused ?? null) ? $answerRefused : null;
$q = $card['question'];
// The questions the search waits on, before anything is searched: on one card, in the request's language (QuestionCard).
$qs = is_array($card['questions'] ?? null) && $q !== null ? $card['questions'] : null;
$ask = $qs !== null && is_array($card['ask'] ?? null) ? $card['ask'] : null;
$review = (bool) $card['review'];
$editable = $review || $q !== null;
$hasPlan = $card['planId'] !== null && $q === null;
$form = static fn(string $part, string $cls = 'inline'): string => 'class="' . $cls . '" method="post" action="' . $h($base . $part) . '" hx-post="' . $h($base . $part) . '" hx-target="#plan-card" hx-swap="outerHTML"';
$hi = static fn(string $k): string => in_array($k, (array) $changed, true) ? ' changed' : '';
// A changed line says so in words too, not only by its look.
$tag = static fn(string $k): string => in_array($k, (array) $changed, true) ? '<span class="pc-tag">Changed</span>' : '';
$x = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4.5 4.5l7 7M11.5 4.5l-7 7"/></svg>';
$pen = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.5 2.5l3 3L6 13H3v-3z"/></svg>';
// A line: its name, what it says, the pencil that opens its editor (when it can change here) and the editor.
$line = static function (string $key, string $name, string $shown, ?string $editor) use ($h, $hi, $tag, $pen, $open): string {
    $edit = $editor !== null;
    $openNow = $edit && $open === $key;
    return '<div class="pc-line' . $hi($key) . ($openNow ? ' editing' : '') . '" id="pc-' . $key . '" data-pc-line>'
        . '<dt>' . $h($name) . $tag($key) . '</dt><dd><span class="pc-v" dir="auto">' . $shown . '</span>'
        . ($edit ? '<button class="pc-pen" type="button" data-pc-edit aria-expanded="' . ($openNow ? 'true' : 'false') . '" aria-controls="pc-' . $key . '-f" aria-label="Change ' . $h(mb_strtolower($name)) . '" title="Change">' . $pen . '</button>' : '')
        . ($edit ? '<div class="pc-ed" id="pc-' . $key . '-f"' . ($openNow ? '' : ' hidden') . '>' . $editor . '</div>' : '')
        . '</dd></div>';
};
$acts = static fn(string $busy = 'Saving…'): string => '<span class="pc-acts"><button class="btn sm" type="submit" data-busy="' . $busy . '">Save</button><button class="textbtn" type="button" data-pc-cancel>Cancel</button></span>';
$remove = static function (string $part, array $fields, string $label) use ($form, $h, $x): string {
    $in = '';
    foreach ($fields as $k => $v) { $in .= '<input type="hidden" name="' . $h($k) . '" value="' . $h($v) . '">'; }
    return '<form ' . $form($part) . '>' . $in . '<button class="chip-x" type="submit" aria-label="' . $h($label) . '" title="Remove" data-busy="…">' . $x . '</button></form>';
};
$cost = $card['cost'];
$since = (array) ($since ?? []);
// From run 2 the card is the next run's ("Before run 2"): "Nothing has run yet" would be false.
$next = (int) ($card['wb']['nextRun'] ?? 1);
// The search's first look (FirstLook), when its reading is not sure: running (the card read only, Proceed off until it ends, Skip
// the look), its rows once it ended, or why there is none. Until the run starts, the card is the run's ("Before the run"): its
// looks are no run of their own, and its plan changes and plans again as before any run.
$look = is_array($card['look'] ?? null) ? $card['look'] : null;
$lookState = (string) ($look['state'] ?? '');
$sampling = $lookState === \App\Lib\Harvester\Service\FirstLook::RUNNING;
// "Look first", offered beside Proceed on a new search's first run (FirstLook::offers): a small pass before the run, approving nothing.
$offered = $lookState === \App\Lib\Harvester\Service\FirstLook::OFFERED;
$looked = !empty($card['looked']);
$later = $review && $q === null && ($card['planning'] ?? null) === null && $next >= 2 && !$looked;
$notYet = $looked ? 'Only the first look has run.' : 'Nothing has run yet.';
$mins = static fn(float $sec): string => $sec < 60 ? 'under a minute' : number_format((int) ceil($sec / 60)) . ' min';
?>
<section class="plancard" id="plan-card" aria-labelledby="pc-title" data-plan-card<?= $editable ? ' data-editable' : '' ?><?= $ask !== null && $ask['lang'] !== 'en' ? ' lang="' . $h($ask['lang']) . '"' : '' ?><?= !empty($oob) ? ' hx-swap-oob="true"' : '' ?>>
  <div class="pc-head">
    <h3 id="pc-title"><?= $ask !== null ? $h($ask['title']) : ($later ? 'Before run ' . $next : ($sampling || $looked ? 'Before the run' : ($editable || ($card['planning'] ?? null) !== null ? 'Before we start' : 'The plan'))) ?></h3>
    <p class="hint"><?php if (($card['planning'] ?? null) !== null): ?><?= $h($notYet) ?><?php elseif ($ask !== null): ?><?= $h($ask['hint']) ?><?php elseif ($sampling): ?>Nothing more runs until you proceed.<?php elseif ($looked && $lookState === \App\Lib\Harvester\Service\FirstLook::SHOWN): ?>The run starts when you proceed and keeps these rows.<?php elseif ($looked && $review): ?>The run starts when you proceed. Change any line first.<?php elseif ($later): ?>Run <?= $next ?> starts when you proceed. Change any line first.<?php elseif ($review): ?>Nothing has run yet. Change any line, then Proceed.<?php else: ?>What the next run reads and keeps. Advanced setup changes it.<?php endif ?></p>
  </div>
  <?php if ($since !== []): ?>
  <section class="pc-since" aria-labelledby="pc-since-title">
    <h4 id="pc-since-title">Changed since the last plan</h4>
    <ul class="pr-list"><?php foreach ($since as $c): ?><li class="pr-change"><?php (static function (array $line, \Closure $h): void { include __DIR__ . '/_change_line.tpl.php'; })($c, $h) ?></li><?php endforeach ?></ul>
  </section>
  <?php endif ?>
  <?php if (!$editable && ($adj = $card['adjusted'] ?? null) !== null): $undo = '/datasets/' . $id . '/adjustments/undo'; ?>
  <section class="pc-adj" aria-labelledby="pc-adj-title">
    <h4 id="pc-adj-title"><?= $h(\App\Lib\Harvester\Service\AdjustedRules::heading($adj['after'])) ?></h4>
    <?php if (!$adj['undone']): ?><p class="hint">The next runs use them.</p><?php endif ?>
    <ul class="pc-list"><?php foreach ($adj['items'] as $it): ?><li dir="auto"><?= $h($it) ?></li><?php endforeach ?></ul>
    <?php if ($adj['undone']): ?>
    <p class="msg info" role="status">Undone: the search runs as planned from the next run.</p>
    <?php else: ?>
    <form class="inline" method="post" action="<?= $h($undo) ?>" hx-post="<?= $h($undo) ?>" hx-target="#wb-state" hx-swap="outerHTML"><button class="btn ghost sm" type="submit" data-busy="Undoing…">Undo these changes</button></form>
    <?php endif ?>
  </section>
  <?php endif ?>
  <?php if (($error ?? '') !== ''): ?><p class="msg err" role="alert"><?= $h($error) ?></p><?php endif ?>
  <?php if ($review && is_array($rf = $card['wb']['replanFailed'] ?? null)): /* the change could not be planned, the reviewed plan kept (ReplanSnapshot); Edit puts the words back in the prompt */ ?><p class="msg err act" role="alert"><span><?= $h(\App\Lib\Harvester\Service\ReplanSnapshot::said($rf)) ?></span><?php if ($rf['change'] !== ''): ?> <a class="btn ghost sm" href="#cmp-text" data-cc-fill="<?= $h($rf['change']) ?>" aria-label="Edit your change">Edit</a><?php endif ?></p><?php endif ?>
  <?= (string) ($errorHtml ?? '') /* the content check's refusal, with the policy's (and the review's) link: RefusalCopy */ ?>
  <?php if (($said ?? '') !== ''): ?><p class="msg ok" role="status"><?= $h($said) ?></p><?php endif ?>

  <?php if ($sampling): ?>
  <section class="pc-look" aria-labelledby="pc-look-t" aria-busy="true" data-pc-look="running">
    <h4 class="pc-sec" id="pc-look-t">A first look</h4>
    <p class="pc-look-wait" role="status"><span class="spin" aria-hidden="true"></span><span>Taking a first look… <span class="hint"><?= $h((string) ($look['limits'] ?? '')) ?></span></span></p>
  </section>
  <?php elseif ($lookState === \App\Lib\Harvester\Service\FirstLook::SHOWN):
    // Its rows (at most FirstLook::ROWS), as the table has them: Cut asks why, ✎ takes a note (workbook.js), each steering the run.
    $lookRows = (array) ($look['rows'] ?? []);
    $found = (int) ($look['found'] ?? count($lookRows));
    $cutN = (int) ($look['cut'] ?? 0);
    $labels = array_column($card['columns'], 'label');
    $lookSaid = number_format($found) . ($found === 1 ? ' row' : ' rows') . ($cutN > 0 ? ', ' . number_format($cutN) . ' cut' : '')
        . ((string) ($look['spend'] ?? '') !== '' ? ' · ' . $look['spend'] : '');
  ?>
  <section class="pc-look" aria-labelledby="pc-look-t" data-pc-look="shown">
    <h4 class="pc-sec" id="pc-look-t">A first look <span class="pc-look-n"><?= $h($lookSaid) ?></span></h4>
    <?php if ($lookRows === []): ?>
    <p class="hint">It found no rows.</p>
    <?php else: ?>
    <table class="pc-look-rows" data-look-rows aria-labelledby="pc-look-t">
      <thead class="sr-only"><tr><th scope="col"><?= $h($labels[0] ?? 'Name') ?></th><th scope="col"><?= $h(implode(', ', array_slice($labels, 1))) ?></th><th scope="col">Actions</th></tr></thead>
      <tbody><?php foreach ($lookRows as $lr) { (static function (array $row, array $labels, string $datasetId): void { $oob = false; include __DIR__ . '/_look_row.tpl.php'; })($lr, $labels, (string) $datasetId); } ?></tbody>
    </table>
    <?php if ($found + $cutN > count($lookRows)): ?><p class="hint">+<?= number_format($found + $cutN - count($lookRows)) ?> more in the table.</p><?php endif ?>
    <?php endif ?>
  </section>
  <?php endif ?>

  <?php if ($ask !== null):
    // The questions, before anything is searched (Understanding\Understander): each its options, its best guess first and marked,
    // and an "Other" box for the person's own words. Continue sends what is answered (a question left unanswered keeps its best
    // guess; DatasetController: answers[id], other[id]); "Use your best guesses" skips them all (best_guesses). While they are
    // sent, the card takes no other input (details.js).
    $answerUrl = '/datasets/' . $id . '/search/answer';
    $typedMap = is_array($answerRefused['typed_map'] ?? null) ? $answerRefused['typed_map'] : [];
    // An answer sent the one-question way (an old form, the API's words): its words go back in the first question's box.
    if (is_string($answerRefused['typed'] ?? null) && $answerRefused['typed'] !== '' && $qs !== []) { $typedMap += [$qs[0]['id'] => $answerRefused['typed']]; }
  ?>
  <?php (static function (array $qs, array $ask, string $answerUrl, string $target, array $typedMap, string $refusedHtml, \Closure $h): void { include __DIR__ . '/_question_card.tpl.php'; })(
      $qs, $ask, $answerUrl, '#wb-state', $typedMap, $answerRefused !== null ? (string) ($answerRefused['html'] ?? '') : '', $h); ?>
  <?php endif ?>

  <?php if (($card['planning'] ?? null) !== null): ?>
  <p class="msg info pc-planning" role="status"><span class="spin" aria-hidden="true"></span>Planning: <?= $h(lcfirst((string) $card['planning'])) ?>. The plan shows here when it is ready.</p>
  <?php elseif ($hasPlan): ?>
  <h4 class="pc-sec">What</h4>
  <dl class="pc-lines">
    <?php
      $row = $card['row'];
      $rowShown = $row['kind'] !== '' ? $h($row['kind']) . ($row['criteria'] !== '' ? '<small dir="auto">' . $h($row['criteria']) . '</small>' : '') : '<span class="hint">Not said</span>';
      echo $line('row', 'One row', $rowShown, $editable ? '<form ' . $form('row', 'pc-form') . '>'
        . '<label class="field"><span>One row is</span><input type="text" name="kind" maxlength="80" required value="' . $h($tv('row', 'kind', $row['kind'])) . '" dir="auto"></label>'
        . '<label class="field"><span>What makes it count <small>optional</small></span><input type="text" name="criteria" maxlength="' . \App\Lib\Harvester\Understanding\Assignment::MAX_CRITERIA . '" value="' . $h($tv('row', 'criteria', $row['criteria'])) . '" dir="auto"></label>'
        . $acts() . '</form>' : null);

      // The reading's choices where the request leaves them open (understand_first): its best guesses, then the person's own, one
      // line each in plain words. Before the first run a choice's pencil opens its options or the person's own words; a change
      // plans again (PlanCardController 'assumed', PlanWorkflow::changeAssumption).
      $canChoose = $editable && !empty($card['replannable']);
      $openChoice = $open === 'assumed' && is_string($typed['id'] ?? null) ? $typed['id'] : '';
      foreach (['assumed' => 'Assumed', 'chosen' => 'You chose'] as $group => $name) {
          $items = (array) ($card[$group] ?? []);
          if ($items === []) { continue; }
          echo '<div class="pc-line' . $hi('assumed') . '" id="pc-' . $group . '"><dt>' . $h($name) . $tag('assumed') . '</dt><dd><ul class="pc-list pc-as-list">';
          foreach ($items as $c) {
              $shown = '<span class="pc-v" dir="auto"><span class="pc-as-k">' . $h($c['label']) . ':</span> ' . $h($c['chose']) . '</span>';
              if (!$canChoose) { echo '<li class="pc-as">' . $shown . '</li>'; continue; }
              $lid = 'pc-as-' . $c['id'];
              $openNow = $openChoice === $c['id'];
              $opts = '';
              foreach ($c['options'] as $j => $o) {
                  $opts .= '<label class="pc-opt"><input type="radio" name="choice" value="' . $h($o) . '"' . ($j === 0 ? ' checked' : '') . '><span dir="auto">' . $h($o) . '</span></label>';
              }
              echo '<li class="pc-as' . ($openNow ? ' editing' : '') . '" data-pc-line id="' . $h($lid) . '">' . $shown
                  . '<button class="pc-pen" type="button" data-pc-edit aria-expanded="' . ($openNow ? 'true' : 'false') . '" aria-controls="' . $h($lid) . '-f" aria-label="Change ' . $h(mb_strtolower($c['label'])) . '" title="Change">' . $pen . '</button>'
                  . '<div class="pc-ed" id="' . $h($lid) . '-f"' . ($openNow ? '' : ' hidden') . '><form ' . $form('assumed', 'pc-form') . '><input type="hidden" name="id" value="' . $h($c['id']) . '">'
                  . '<fieldset class="pc-as-opts"><legend class="sr-only">' . $h($c['label']) . '</legend><div class="pc-q-opts">' . $opts . '</div></fieldset>'
                  . '<label class="field"><span>Something else</span><input type="text" name="other" maxlength="200" dir="auto" autocomplete="off" value="' . $h($openNow && is_string($typed['other'] ?? null) ? $typed['other'] : '') . '"></label>'
                  . '<span class="pc-acts"><button class="btn sm" type="submit" data-busy="Planning…">Plan again</button><button class="btn ghost sm" type="button" data-pc-cancel>Cancel</button></span>'
                  . '<small class="hint">A change uses AI.</small></form></div></li>';
          }
          echo '</ul></dd></div>';
      }

      $cols = $card['columns'];
      $colChips = '';
      foreach ($cols as $i => $c) {
          $colChips .= '<span class="pchip"><span dir="auto">' . $h($c['label']) . '</span>'
              . ($editable ? '<span class="pc-move">'
                  . ($i > 0 ? '<form ' . $form('columns') . '><input type="hidden" name="op" value="left"><input type="hidden" name="name" value="' . $h($c['name']) . '"><button class="chip-x" type="submit" aria-label="Move ' . $h($c['label']) . ' earlier" title="Move earlier" data-busy="…">‹</button></form>' : '')
                  . ($i < count($cols) - 1 ? '<form ' . $form('columns') . '><input type="hidden" name="op" value="right"><input type="hidden" name="name" value="' . $h($c['name']) . '"><button class="chip-x" type="submit" aria-label="Move ' . $h($c['label']) . ' later" title="Move later" data-busy="…">›</button></form>' : '')
                  . '</span>' . $remove('columns', ['op' => 'remove', 'name' => $c['name']], 'Remove the column ' . $c['label']) : '')
              . '</span>';
      }
      $shownCols = $h(implode(', ', array_slice(array_column($cols, 'label'), 0, 5))) . (count($cols) > 5 ? ' <small>+' . (count($cols) - 5) . '</small>' : '');
      echo $line('columns', 'Columns', $shownCols !== '' ? $shownCols : '<span class="hint">None yet</span>', $editable ? '<div class="pchips">' . $colChips . '</div>'
        . '<form ' . $form('columns', 'pc-form pc-add') . '><input type="hidden" name="op" value="add"><label class="sr-only" for="pc-col-new">New column</label>'
        . '<input id="pc-col-new" type="text" name="name" maxlength="60" placeholder="Add a column, e.g. Phone" autocomplete="off" dir="auto" value="' . $h($tv('columns', 'name', '')) . '"><button class="btn sm" type="submit" data-busy="Adding…">Add</button>'
        . '<button class="btn ghost sm" type="button" data-pc-cancel>Done</button></form>' : null);

      echo $line('where', 'Where', $card['where'] !== '' ? $h($card['where']) : 'Anywhere', $editable ? '<form ' . $form('where', 'pc-form') . '>'
        . '<label class="field"><span>Where to look <small>empty for anywhere</small></span><input type="text" name="where" maxlength="120" value="' . $h($tv('where', 'where', $card['where'])) . '" placeholder="Anywhere" dir="auto"></label>'
        . $acts() . '</form>' : null);

      // No limit (SearchState::NO_ROW_LIMIT, rows 0 on the card): ticked, it greys the figure it keeps (sj.css .lrow).
      $rowsShown = $card['rows'] > 0 ? (int) $card['rows'] : (int) ($card['rowsSaved'] ?? 500);
      echo $line('rows', 'How many', $card['rows'] > 0 ? 'Up to ' . number_format($card['rows']) . ($card['rows'] === 1 ? ' row' : ' rows') : 'No limit', $editable ? '<form ' . $form('rows', 'pc-form lf') . '>'
        . '<span class="lrow"><label class="lrow-l" for="pc-rows-n">Up to</label><span class="lrow-v"><input id="pc-rows-n" type="number" name="rows" min="1" max="100000" step="1" value="' . $rowsShown . '" inputmode="numeric"><small>rows</small></span>'
        . '<label class="lim-none"><input type="checkbox" name="no_limit" value="1"' . ($card['rows'] > 0 ? '' : ' checked') . '> No limit</label></span>'
        . $acts() . '</form>' : null);
    ?>
  </dl>

  <h4 class="pc-sec">How</h4>
  <dl class="pc-lines">
    <?php
      // Sources (PlanSources): one line each, its tool's name (or its site's), its words, place and language; a line with a
      // reason opens on it. The change cards' keys for these lines (sites, searches) mark it too.
      $srcChanged = array_intersect(['sources', 'sites', 'searches'], (array) $changed) !== [];
      $chev = '<svg class="pc-src-chev" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 3.5l4.5 4.5L6 12.5"/></svg>';
      // A line that runs on the same tool (or site) as the one above it says its name to screen readers only: the name shows
      // once over its lines, never down a column of "Google Search".
      $srcRow = static function (array $l, bool $same = false) use ($h, $editable, $remove, $chev): string {
          // The words in their own direction (an Arabic search reads right to left), the quotes around them in the line's.
          $what = $l['words'] !== '' ? '<q><bdi dir="auto">' . $h($l['words']) . '</bdi></q>'
              : ($l['page'] !== '' ? '<bdi dir="ltr">' . $h($l['page']) . '</bdi>' . $h(\App\Lib\Harvester\Service\PlanSources::pagesSaid($l)) : '');
          $meta = implode(' · ', array_map(static fn(string $m): string => '<bdi>' . $h($m) . '</bdi>', \App\Lib\Harvester\Service\PlanSources::meta($l)));
          // A long site name may be cut on a narrow card (CSS): its title says it whole.
          $body = '<span class="pc-src-n' . ($same ? ' sr-only' : '') . '" dir="auto"' . (mb_strlen($l['name']) > 24 ? ' title="' . $h($l['name']) . '"' : '') . '>' . $h($l['name']) . '</span><span class="pc-src-d">'
              . ($l['via'] !== '' ? '<span class="pc-src-via">' . $h($l['via']) . ':</span> ' : '') . $what
              . ($meta !== '' ? '<span class="pc-src-m">' . ($what !== '' ? ' · ' : '') . $meta . '</span>' : '')
              . ($l['why'] !== '' ? $chev : '') . '</span>';
          $row = $l['why'] !== ''
              ? '<details class="pc-src-why"><summary>' . $body . '</summary><p dir="auto"><span class="sr-only">Why: </span>' . $h($l['why']) . '</p></details>'
              : '<div class="pc-src-l">' . $body . '</div>';
          $cut = $editable && is_array($l['remove'] ?? null) ? $remove($l['remove']['part'], $l['remove']['fields'], 'Remove ' . \App\Lib\Harvester\Service\PlanSources::text($l)) : '';
          return '<li class="pc-src">' . $row . $cut . '</li>';
      };
      $srcRows = static function (array $list) use ($srcRow): string {
          $out = '';
          $prev = null;
          foreach ($list as $l) { $out .= $srcRow($l, $prev === $l['name']); $prev = $l['name']; }
          return $out;
      };
      $sources = $card['sources'];
      $shown = \App\Lib\Harvester\Service\PlanCard::SOURCES_SHOWN;
      echo '<div class="pc-line' . ($srcChanged ? ' changed' : '') . '" id="pc-sources"><dt>Sources' . ($srcChanged ? '<span class="pc-tag">Changed</span>' : '') . '</dt><dd>';
      if ($sources === []) { echo '<span class="hint">None yet</span>'; }
      else {
          echo '<ul class="pc-list pc-srcs">' . $srcRows(array_slice($sources, 0, $shown)) . '</ul>';
          if (count($sources) > $shown) {
              echo '<details class="pc-more"><summary>+' . (count($sources) - $shown) . ' more</summary><ul class="pc-list pc-srcs">' . $srcRows(array_slice($sources, $shown)) . '</ul></details>';
          }
      }
      // A data API left out for its own terms (data_api_terms): one short line each, under the sources.
      foreach ((array) ($card['terms'] ?? []) as $t) { echo '<p class="hint pc-terms" dir="auto">' . $h($t) . '</p>'; }
      if ($editable) {
          // A web address is a page to read, anything else a web search (PlanCardController::sites); the words typed come back after a refusal.
          $addOpen = in_array($open, ['sites', 'searches'], true);
          echo '<details class="pc-more"' . ($addOpen ? ' open' : '') . '><summary>+ add</summary><form ' . $form('sites', 'pc-form pc-add') . '><input type="hidden" name="op" value="add">'
            . '<label class="sr-only" for="pc-site-new">A page to read, or a web search</label><input id="pc-site-new" type="text" name="text" maxlength="300" placeholder="A web address, or a web search" autocomplete="off" dir="auto" value="' . $h($addOpen && is_string($typed['text'] ?? null) ? $typed['text'] : '') . '">'
            . '<button class="btn sm" type="submit" data-busy="Adding…">Add</button></form></details>';
      }
      echo '</dd></div>';

      // The sites it skips: read again with their cross.
      if ($card['skipped'] !== []) {
          echo '<div class="pc-line' . $hi('skipped') . '" id="pc-skipped"><dt>Skipped' . $tag('skipped') . '</dt><dd><div class="pchips">';
          foreach ($card['skipped'] as $s) {
              echo '<span class="pchip skipped"><s dir="auto">' . $h($s['label']) . '</s>' . ($editable ? $remove('sites', ['op' => 'remove', 'kind' => 'skipped', 'value' => $s['value']], 'Read ' . $s['label'] . ' again') : '') . '</span>';
          }
          echo '</div></dd></div>';
      }

      // How it reads, as this install is configured (PlanReading).
      if ($card['reading'] !== []) {
          echo '<div class="pc-line" id="pc-reading"><dt>Reading</dt><dd><ul class="pc-list">';
          foreach ($card['reading'] as $r) { echo '<li><span dir="auto">' . $h($r) . '</span></li>'; }
          echo '</ul></dd></div>';
      }

      echo '<div class="pc-line' . $hi('keep') . '" id="pc-keep"><dt>Keep' . $tag('keep') . '</dt><dd>';
      if ($card['keep'] === []) { echo '<span class="hint">Every row it finds</span>'; }
      else {
          echo '<ul class="pc-list">';
          foreach ($card['keep'] as $k) {
              echo '<li><span dir="auto">' . $h($k['text']) . '</span>';
              if ($editable && $k['kind'] === 'row') {
                  echo '<button class="pc-pen" type="button" data-pc-edit-of="pc-row" aria-label="Change what one row is" title="Change">' . $pen . '</button>';
              } elseif ($editable) {
                  echo $remove('keep', ['kind' => $k['kind'], 'value' => $k['value']], 'Remove the rule ' . $k['text']);
              }
              echo '</li>';
          }
          echo '</ul>';
      }
      echo '</dd></div>';
    ?>
    <?php $nw = (int) ($card['wb']['notesWaiting'] ?? 0); if ($nw > 0): ?>
    <div class="pc-line" id="pc-notes"><dt>Your notes</dt><dd><span class="pc-v">Uses your <?= $nw ?> <?= $nw === 1 ? 'new note' : 'new notes' ?></span><a class="pc-adv" href="#steer" data-steer-open="notes">See them</a></dd></div>
    <?php endif ?>
    <?php /* One calculation (PlanEstimate): the price, the rows expected with a row's cost over them, what finishing takes. With none,
       "not run before" only before any run (Estimates::nextRun estimates every search that ran from its runs). */ ?>
    <div class="pc-line" id="pc-cost"><dt>Cost</dt><dd><?php if ($cost !== null): ?><span class="pc-price"><b class="n"><?= $h($cost['price']) ?></b>, <?= $h($mins((float) $cost['seconds'])) ?></span><?php if ($cost['rows'] !== ''): ?><small data-pc-rows><?= $h($cost['rows']) ?></small><?php endif ?><?php if ($cost['finish'] !== ''): ?><small data-pc-finish><?= $h($cost['finish']) ?></small><?php endif ?><?php if (is_array($card['creditStop'] ?? null)): $cs = $card['creditStop']; ?><small data-pc-credit-stop>It stops to ask you at <?= number_format((int) $cs['cap']) ?> credits, before it finishes.</small><?php if ($review): ?><form <?= $form('credits', 'inline pc-raise') ?>><input type="hidden" name="credits" value="<?= (int) $cs['to'] ?>"><button class="textbtn" type="submit" data-busy="Saving…">Raise it to <?= number_format((int) $cs['to']) ?> credits</button></form><?php endif ?><?php endif ?><?php elseif ($review): ?><?= (int) ($card['wb']['passes'] ?? 0) === 0 && $next <= 1 ? 'Not estimated yet: this search has not run before.' : 'Not estimated: the runs so far left too little to estimate from.' ?><?php else: ?><span class="hint">Set in Advanced setup</span><?php endif ?><?php if ((string) ($card['planningUsed'] ?? '') !== ''): ?><small data-pc-planning><?= $h($card['planningUsed']) ?></small><?php endif ?></dd></div>
    <?php
      // The credit limit it asks you past (PlanCard: credits, 0 for No limit), changed in place as How many is: a figure with its
      // separators, read back as typed, or No limit (the figure kept under it: ticked, it greys). A run past it waits for your OK.
      $cr = (int) ($card['credits'] ?? 0);
      $crFigure = $tv('credits', 'credits', number_format($cr > 0 ? $cr : max(1, (int) ($card['creditsSaved'] ?? 1000))));
      echo $line('credits', 'Credit limit', $cr > 0 ? 'Asks you past ' . number_format($cr) . ' credits' : 'No limit', $editable ? '<form ' . $form('credits', 'pc-form lf') . '>'
        . '<span class="lrow"><label class="lrow-l" for="pc-credits-n">Ask past</label><span class="lrow-v"><input id="pc-credits-n" type="text" name="credits" value="' . $h($crFigure) . '" inputmode="numeric" autocomplete="off"' . ($open === 'credits' ? ' aria-invalid="true"' : '') . '><small>credits</small></span>'
        . '<label class="lim-none"><input type="checkbox" name="no_limit" value="1"' . ($cr > 0 ? '' : ' checked') . '> No limit</label></span>'
        . $acts() . '</form>' : null);
    ?>
    <?php
      // The run's time limit (TimeLimit), beside the cost: changed in place before the first run and between runs (PlanCard::time),
      // a preset at one click or a whole number in minutes or hours; it plans nothing. Under it, when the plan's work takes longer,
      // that the run likely stops there before its row target.
      $t = $card['time'];
      $timeEditor = null;
      if ($t['editable']) {
          $presets = '';
          foreach (\App\Lib\Harvester\Domain\TimeLimit::PRESETS as $p) {
              $presets .= '<form ' . $form('time') . '><input type="hidden" name="seconds" value="' . $p . '"><button type="submit" aria-pressed="'
                  . ($p === $t['seconds'] ? 'true' : 'false') . '">' . $h(\App\Lib\Harvester\Domain\TimeLimit::said($p)) . '</button></form>';
          }
          [$num, $unit] = \App\Lib\Harvester\Domain\TimeLimit::formValue($t['seconds']);
          $num = $tv('time', 'time', (string) $num);
          $unit = $tv('time', 'unit', $unit);
          $timeEditor = '<div class="seg pc-time-presets" role="group" aria-label="Time limit">' . $presets . '</div>'
            . '<form ' . $form('time', 'pc-form pc-time-own lf') . '><span class="unit"><label class="sr-only" for="pc-time-n">Time limit</label>'
            . '<input id="pc-time-n" type="number" name="time" min="1" max="4320" step="1" required value="' . $h($num) . '" inputmode="numeric"' . ($open === 'time' ? ' aria-invalid="true"' : '') . '>'
            . '<label class="sr-only" for="pc-time-u">Unit</label><select id="pc-time-u" name="unit">'
            . '<option value="min"' . ($unit === 'min' ? ' selected' : '') . '>min</option><option value="h"' . ($unit === 'h' ? ' selected' : '') . '>h</option></select></span>'
            . $acts() . '</form>';
      }
      echo $line('time', 'Time limit', $h($t['said']) . ($t['stop'] !== '' ? '<small data-pc-time-stop>' . $h($t['stop']) . '</small>' : ''), $timeEditor);
    ?>
  </dl>
  <?php elseif ($q === null): ?>
  <p class="hint">No plan yet. It shows here once the search has planned.</p>
  <?php endif ?>

  <?php if ($q !== null): /* the questions have their own buttons: no plan yet to proceed with */ ?>
  <?php elseif ($editable || $sampling): ?>
  <div class="pc-sticky">
  <div class="pc-go">
    <form id="pc-go" class="inline" method="post" action="/datasets/<?= $h($id) ?>/search/approve" hx-post="/datasets/<?= $h($id) ?>/search/approve" hx-target="#wb-state" hx-swap="outerHTML" data-pc-proceed>
      <input type="hidden" name="start_right_away_shown" value="1">
      <?php if (!$sampling): ?><label class="check"><input type="checkbox" name="start_right_away" value="1"<?= !empty($card['wb']['ready']['rightAway']) ? ' checked' : '' ?>> Start right away next time when it costs less than my limit</label><?php endif ?>
    </form>
    <span class="btns">
      <?php if ($sampling): /* Skip the look: the run goes on now, the look's pass as its first (SearchLoop::skipLook) */ ?>
      <form class="inline" method="post" action="/datasets/<?= $h($id) ?>/search/skip-look" hx-post="/datasets/<?= $h($id) ?>/search/skip-look" hx-target="#wb-state" hx-swap="outerHTML" data-pc-skip-look><button class="btn ghost" type="submit" data-busy="Starting…">Skip the look</button></form>
      <?php else: ?>
      <a class="pc-adv" href="#details=setup" data-details="setup">Advanced setup</a>
      <?php endif ?>
      <?php if ($offered): /* Look first: SearchLoop::lookFirst, the run waits for Proceed after it */ ?>
      <form class="inline" method="post" action="/datasets/<?= $h($id) ?>/search/look" hx-post="/datasets/<?= $h($id) ?>/search/look" hx-target="#wb-state" hx-swap="outerHTML" data-pc-look-first><button class="btn ghost" type="submit" data-busy="Starting…" aria-describedby="pc-look-lim">Look first</button></form>
      <?php endif ?>
      <?php if ($sampling): ?>
      <button class="btn primary" type="submit" form="pc-go" disabled aria-describedby="pc-why">Proceed</button>
      <?php else: ?>
      <button class="btn primary" type="submit" form="pc-go" data-busy="Starting…">Proceed</button>
      <?php endif ?>
    </span>
    <?php if ($sampling): ?><p class="hint pc-why" id="pc-why">Proceed opens once the first look ends.</p><?php endif ?>
    <?php if ($offered): ?><p class="hint pc-why" id="pc-look-lim"><?= $h((string) ($look['offer'] ?? '')) ?></p><?php endif ?>
  </div>
  <?php /* The change in the person's own words: the composer at the panel's foot (spec P2) plans again with it. */ ?>
  </div>
  <?php else: ?>
  <p class="pc-foot"><a class="pc-adv" href="#details=setup" data-details="setup">Advanced setup</a></p>
  <?php endif ?>
</section>
