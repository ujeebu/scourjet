<?php
/**
 * Setup, What: the Request card (name and what it looks for) and the Plan card (the generated
 * plan's version, what it expects and costs, its keywords and seed URLs as tag inputs, and the
 * planner's changes after the first pass with their Undo). Saving keywords while a pass runs
 * makes a new plan version for the next pass (RunService::editPlan). Included by
 * _details_setup.tpl.php (shares its variables and helpers).
 */
$name      = (string) ($dataset['name'] ?? '');
$objective = (string) ($dataset['objective'] ?? '');
// The request as the person wrote it (Dataset::$request): shown beside what the drafter made of it, when it says more.
$request   = trim((string) ($dataset['request'] ?? ''));
$planId    = (string) ($plan['id'] ?? '');
$planState = (string) ($plan['status'] ?? '');
$queries   = array_values(array_filter(array_map('strval', (array) ($plan['body']['queries'] ?? []))));
$seeds     = array_values(array_filter(array_map('strval', (array) ($plan['body']['seeds'] ?? []))));
// What was typed in a form the content check refused: shown again in it, nothing saved (the summary above keeps the plan's).
$typed     = (array) ($typed ?? []);
$typedList = static fn(string $k, array $plan): array => is_array($typed[$k] ?? null) ? array_values(array_map('strval', $typed[$k])) : $plan;
$supplyMin = (int) ($plan['feasibility']['supplyRange']['min'] ?? 0);
$supplyMax = (int) ($plan['feasibility']['supplyRange']['max'] ?? 0);
$perPass   = (int) ($plan['creditEstimate']['perCycle'] ?? 0);
// The plan's estimate a row, as the plan-ready card says it (Workbook::plannedPerRow).
$perRow    = \App\Lib\Harvester\Service\Workbook::plannedPerRow((array) ($plan['creditEstimate'] ?? []), (array) ($plan['feasibility']['supplyRange'] ?? []));
// "a, b, c and 9 more": the first few, the rest counted.
$few = static function (array $items, int $n = 3) use ($h): string {
    $shown = array_slice($items, 0, $n);
    return $h(implode(', ', $shown)) . (count($items) > $n ? ' and ' . number_format(count($items) - $n) . ' more' : '');
};
$hosts = [];
foreach ($seeds as $u) { $host = preg_replace('/^www\./', '', strtolower((string) parse_url($u, PHP_URL_HOST))); if ($host !== '' && !in_array($host, $hosts, true)) { $hosts[] = $host; } }
?>
<div class="ssec" id="ss-what">
  <h3 class="ssec-h">What</h3>
  <?= $card('what', 'Request') ?>
    <dl class="sum">
      <dt>Name</dt><dd dir="auto"><?= $h($name) ?></dd>
      <?php if ($request !== '' && $request !== trim($objective)): ?><dt>You asked</dt><dd dir="auto" class="clamp"><?= $h($request) ?></dd><?php endif ?>
      <dt>Looking for</dt><dd dir="auto" class="clamp"><?= $h($objective !== '' ? $objective : 'Not written') ?><?php if ($hasRuns): ?><small>Fixed after the first run.</small><?php endif ?></dd>
    </dl>
    <?= $savedNote('what', $hasRuns ? 'The new name shows everywhere now.' : '') ?>
    <form<?= $formAttrs('what') ?> <?= $hx('/datasets/' . $hid . '/settings') ?>>
      <?= $formHead('Request') ?>
      <input type="hidden" name="group" value="what">
      <label class="field"><span>Name</span>
        <input type="text" name="name" value="<?= $h($name) ?>" dir="auto"<?= isset($errors['name']) ? ' aria-invalid="true"' : '' ?>>
      </label>
      <?= $err('name') ?>
      <label class="field"><span>Looking for</span>
        <textarea name="objective" rows="3" dir="auto"<?= $hasRuns ? ' disabled' : '' ?><?= isset($errors['objective']) ? ' aria-invalid="true"' : '' ?>><?= $h($objective) ?></textarea>
      </label>
      <?= $err('objective') ?>
      <?php if ($hasRuns): ?><p class="hint">Fixed after the first run. Start a new search to look for something else.</p><?php endif ?>
      <?= $formActs() ?>
    </form>
  </section>

  <?= $card('plan', 'Plan', $plan !== null) ?>
    <?php if ($plan === null): ?>
      <p class="hint">No plan yet.</p>
      <form class="inline" method="post" action="/datasets/<?= $hid ?>/plan/draft">
        <button class="btn ghost sm" type="submit" data-busy="Drafting…">Draft a plan</button>
      </form>
    <?php else: ?>
      <dl class="sum">
        <dt>Plan</dt><dd>Version <?= (int) ($plan['version'] ?? 1) ?>, <?= $planState === 'draft' ? 'not approved yet' : 'in use' ?></dd>
        <dt>Expected</dt><dd><?= $supplyMax > 0 ? number_format($supplyMin) . ' to ' . number_format($supplyMax) . ' rows' . ($perRow !== null ? ', ' . $h($perRow) : '') : 'Not estimated' ?></dd>
        <dt>A run</dt><dd><?= $perPass > 0 ? 'About ' . number_format($perPass) . ' credits' : 'Not estimated' ?></dd>
        <dt>Keywords</dt><dd dir="auto"><?= $queries === [] ? 'None' : number_format(count($queries)) . ': ' . $few($queries) ?></dd>
        <dt>Seed URLs</dt><dd><?= $seeds === [] ? 'None' : number_format(count($seeds)) . ': ' . $few($hosts) ?></dd>
      </dl>
      <?php
        // What the search looks for, as the request was read before drafting (understand_first): shown, and corrected here.
        $understood = \App\Lib\Harvester\Understanding\Assignment::fromArray($plan['body']['understanding'] ?? ($dataset['sources']['understanding'] ?? null));
        if ($understood !== null && $understood->usable()):
      ?>
        <div class="understood">
          <p><b><?= $h($understood->lookingFor()) ?></b><?php foreach ($understood->facts as $f): ?>
            <?= $h($f['name']) ?>: <?= $h(rtrim($f['fact'], '. ')) ?> (<a href="<?= $h($f['url']) ?>" target="_blank" rel="noopener nofollow"><?= $h((string) preg_replace('/^www\./', '', (string) parse_url($f['url'], PHP_URL_HOST))) ?></a>).<?php endforeach ?></p>
          <?php if ($understood->relationPhrase() !== '' || $understood->answer !== null): ?>
            <p class="hint"><?= $understood->relationPhrase() !== '' ? 'You asked for ' . $h($understood->relationPhrase()) . '.' : '' ?><?= $understood->answer !== null ? ' Your answer: ' . $h($understood->answer) . '.' : '' ?></p>
          <?php endif ?>
          <form class="sform" <?= $hx('/plans/' . $h(rawurlencode($planId)) . '/edit') ?>>
            <input type="hidden" name="understanding" value="1">
            <label class="field"><span>One row is</span>
              <input type="text" name="kind" value="<?= $h(is_string($typed['kind'] ?? null) ? $typed['kind'] : $understood->kind) ?>" maxlength="80" dir="auto"<?= isset($errors['understanding']) ? ' aria-invalid="true"' : '' ?>>
            </label>
            <label class="field"><span>Counts when it</span>
              <input type="text" name="criteria" value="<?= $h(is_string($typed['criteria'] ?? null) ? $typed['criteria'] : $understood->criteria) ?>" maxlength="<?= \App\Lib\Harvester\Understanding\Assignment::MAX_CRITERIA ?>" dir="auto">
            </label>
            <?= $err('understanding') ?>
            <div class="factions">
              <button class="btn sm" type="submit" data-busy="Saving…">Save what to look for</button>
              <span class="hint">Applies from the next run.</span>
            </div>
            <?= $savedNote('understanding') ?>
          </form>
        </div>
      <?php endif ?>
      <?php if ($planState === 'draft'): ?>
        <form class="inline" method="post" action="/plans/<?= $h(rawurlencode($planId)) ?>/approve">
          <button class="btn primary sm" type="submit" data-busy="Starting…">Approve and run</button>
        </form>
      <?php endif ?>
      <?= $savedNote('plan', $active ? 'Applies from the next run. The current run keeps its plan.' : 'Applies from the next run.') ?>
      <form<?= $formAttrs('plan') ?> <?= $hx('/plans/' . $h(rawurlencode($planId)) . '/edit') ?>>
        <?= $formHead('Plan') ?>
        <div class="field"><span id="sk-label">Keywords</span>
          <div class="tags" data-tags>
            <div class="tags-box" hidden><input type="text" class="tags-input" aria-labelledby="sk-label" placeholder="Type a keyword, press Enter" dir="auto"></div>
            <textarea name="queries" class="tags-src" rows="3" aria-labelledby="sk-label" dir="auto"><?= $h(implode("\n", $typedList('queries', $queries))) ?></textarea>
          </div>
        </div>
        <div class="field"><span id="ss-label">Seed URLs</span>
          <div class="tags" data-tags>
            <div class="tags-box" hidden><input type="text" class="tags-input" aria-labelledby="ss-label" placeholder="Paste a listing page URL, press Enter"></div>
            <textarea name="seeds" class="tags-src" rows="2" aria-labelledby="ss-label"><?= $h(implode("\n", $typedList('seeds', $seeds))) ?></textarea>
          </div>
        </div>
        <?= $err('plan') ?>
        <p class="hint"><?= $active ? 'The current run keeps its plan.' : 'Applies from the next run.' ?></p>
        <?= $formActs() ?>
      </form>
    <?php endif ?>
    <?php
      // The planner's adjustments after pass 1 stay listed here, with their Undo, whether or not the
      // note on the workbook was dismissed with OK. Changes it proposed instead (`proposed`) wait on the
      // feed's card: nothing was adjusted to list or undo.
      $selfCheck = (array) ($dataset['stats']['self_check'] ?? []);
      $adjNote = array_key_exists('proposed', $selfCheck) ? '' : trim((string) ($selfCheck['note'] ?? ''));
      // The heading says when; the note says what ("Adjusted after pass 1: added ..." is the engine's own wording).
      $adjNote = (string) preg_replace('/^Adjusted after pass \d+:\s*/', '', $adjNote);
      $adjNote = mb_strtoupper(mb_substr($adjNote, 0, 1)) . mb_substr($adjNote, 1);
    ?>
    <?php if ($adjNote !== ''): ?>
      <div class="adj-setup" id="setup-adjusted">
        <span class="field"><span>Changes after the first run</span></span>
        <p class="hint" dir="auto"><?= $h($adjNote) ?></p>
        <?php if (empty($selfCheck['undone'])): ?>
        <form class="inline" method="post" action="/datasets/<?= $hid ?>/adjustments/undo"><button class="btn ghost sm" type="submit" data-busy="Undoing…">Undo these changes</button></form>
        <?php else: ?>
        <p class="hint">Undone: the search runs as planned from the next run.</p>
        <?php endif ?>
      </div>
    <?php endif ?>
  </section>
</div>
