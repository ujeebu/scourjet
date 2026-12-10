<?php
/**
 * Details, Setup: everything configurable for this search, summary first. Each group is a short
 * card of "label: value" lines in plain words with one Edit that opens just that group's form (in
 * place; a bottom sheet on a phone) with Save and Cancel (details.js). The groups, most used
 * first, under a short nav: What (Request, Plan), Limits, Behaviour (Runs, Reading pages,
 * Providers), Duplicates, then the danger zone apart (Start over, Delete). The schema
 * editor is the Columns tab. Saving swaps this pane in place (HTMX) and works without JS (302
 * back to the open sheet); while a pass runs, a change it reads asks how to apply it first
 * (Apply this change, DatasetController::askApply).
 *
 * Vars: $datasetId, $dataset (Dataset::toArray(), with resubmitted values after an error),
 * $plan (?PlanVersion::toArray()), $hasRuns, $active, $limits (the search's limits, the
 * fallback for budget keys it hasn't saved), $errors (field => message), $saved (the group just
 * saved), $editing (the group whose form stays open: the one an error came back to),
 * $review (Review's dry run of the duplicates, shown at Duplicates: RunService::rematch, or null),
 * $duplicatesMerged, $duplicatesSkipped, $duplicatesDismissed (pairs Review just merged, skipped as stale, or dismissed: null when none was),
 * $routingRoles (the install's routing: each role's connections in order), $startOver (null, or ['confirm' => Start over's confirm text] when it is offered).
 * Top-level string vars ($datasetId, $saved, $editing) arrive HTML-escaped from the view layer.
 */
$h    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$hid  = $h(rawurlencode($datasetId));
// A field's error: a sentence, or a message the server built as HTML (a content check's refusal with its links: RefusalCopy::html).
$err  = static fn(string $k): string => !isset($errors[$k]) ? '' : (is_array($errors[$k]) ? (string) ($errors[$k]['html'] ?? '')
    : '<p class="msg err field" role="alert">' . htmlspecialchars((string) $errors[$k], ENT_QUOTES, 'UTF-8') . '</p>');
$editing = (string) ($editing ?? '');
$savedNote = static function (string $group, string $when = '') use ($saved, $active): string {
    if ($saved !== $group) { return ''; }
    $when = $when !== '' ? $when : 'Applies from the next run.';
    return '<p class="msg ok" role="status">Saved. ' . htmlspecialchars($when, ENT_QUOTES, 'UTF-8') . '</p>';
};
$hx   = static fn(string $action): string => 'method="post" action="' . $action . '" hx-post="' . $action . '" hx-target="#details-pane" hx-swap="innerHTML"';
// A group card's opening and its Edit button; $form is the id of the form Edit opens.
$card = static function (string $key, string $title, bool $edit = true) use ($h, $editing): string {
    $id = 'sgc-' . $key;
    return '<section class="sgc' . ($editing === $key ? ' editing' : '') . '" id="' . $id . '" aria-labelledby="' . $id . '-h" data-sgc>'
        . '<div class="sgc-head"><h4 id="' . $id . '-h">' . $h($title) . '</h4>'
        . ($edit ? '<button class="btn ghost sm" type="button" data-sgc-edit aria-controls="' . $id . '-f" aria-expanded="' . ($editing === $key ? 'true' : 'false') . '">Edit<span class="sr-only"> ' . $h(lcfirst($title)) . '</span></button>' : '')
        . '</div>';
};
// The form's own head (its title on a phone's bottom sheet) and its Save and Cancel.
$formHead = static fn(string $title): string => '<p class="sgc-ftitle" aria-hidden="true">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</p>';
$formActs = static fn(string $busy = 'Saving…'): string => '<div class="factions sgc-acts"><button class="btn primary sm" type="submit" data-busy="' . $busy . '">Save</button>'
    . '<button class="btn ghost sm" type="button" data-sgc-cancel>Cancel</button></div>';
$formAttrs = static fn(string $key): string => ' class="sform sgc-form" id="sgc-' . $key . '-f"' . ($editing === $key ? '' : ' hidden');
$view = APP_VIEW_PATH . SEP . 'dataset' . SEP;
?>
<div class="setup s2">
  <nav class="snav" aria-label="Setup sections">
    <a href="#ss-what" data-snav>What</a><a href="#ss-limits" data-snav>Limits</a><a href="#ss-behaviour" data-snav>Behaviour</a><a href="#ss-duplicates" data-snav>Duplicates</a><a href="#ss-danger" data-snav>Danger</a>
  </nav>
  <?php include $view . '_setup_what.tpl.php'; ?>
  <?php include $view . '_setup_limits.tpl.php'; ?>
  <?php include $view . '_setup_behaviour.tpl.php'; ?>
  <?php include $view . '_setup_duplicates.tpl.php'; ?>
  <div class="ssec" id="ss-danger">
    <h3 class="ssec-h">Danger zone</h3>
    <section class="sgc danger-zone" aria-label="Start over or delete">
      <?php if (is_array($startOver ?? null)): ?>
      <form class="dz-row" method="post" action="/datasets/<?= $hid ?>/start-over" data-confirm="<?= $h($startOver['confirm']) ?>" data-confirm-title="Start over" data-confirm-variant="danger" data-confirm-ok="Start over">
        <p><b>Start over</b><span class="hint">Deletes the rows, your marks, your notes and the run history, then runs this search again from its plan. You check the plan before it runs.</span></p>
        <button class="btn ghost sm" type="submit" data-busy="Starting over…">Start over</button>
      </form>
      <?php elseif ($active): ?>
      <p class="dz-row"><span><b>Start over</b><span class="hint">Offered once no run is in progress. To start over with a change to the plan, the reading, the providers or the columns, save it while a run is going: you are asked how to apply it.</span></span></p>
      <?php endif ?>
      <form class="dz-row" method="post" action="/datasets/<?= $hid ?>/delete" data-confirm="Delete this search and all its rows? This can't be undone." data-confirm-title="Delete search" data-confirm-variant="danger" data-confirm-ok="Delete">
        <p><b>Delete search</b><span class="hint">The search and all its rows, for good.</span></p>
        <button class="btn ghost sm dz-del" type="submit" data-busy="Deleting…">Delete search</button>
      </form>
    </section>
  </div>
  <span class="snav-end" data-snav-end aria-hidden="true"></span>
</div>
