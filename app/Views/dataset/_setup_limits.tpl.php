<?php
/**
 * Setup, Limits: the hard caps, the approval threshold, the monthly caps, plateau tolerance and
 * page reuse, as a few plain lines; Edit opens the fields. Plateau tolerance only for a search engine v1 runs: engine v2's
 * action loop replaces v1's rounds and their tolerance (Engine\Run\ActionLoop, its own stop rules), so it is no option there. Saved on the dataset's budget, which
 * the next run reads; while a pass runs, Apply this change offers From the next pass (the search
 * running now takes them) or Stop and start over. Included by _details_setup.tpl.php (shares its
 * variables and helpers).
 */
$b = (array) ($dataset['budget'] ?? []);
// The saved budget value, else what the search uses now (its limits / the defaults).
$pick = static fn(string $key, int $fallback): int => (is_numeric($b[$key] ?? null) && $b[$key] > 0) ? (int) $b[$key] : $fallback;
$llmCap = (float) ($b['llm_budget_monthly_usd'] ?? 0);
$hostedCost = \App\Lib\Account\CostDisplay::hosted();
$plateauRead = \App\Lib\Engine\EngineChoice::of((array) ($dataset['sources'] ?? [])) === \App\Lib\Engine\EngineChoice::V1;
// Credits mean something here (hosted, or a Ujeebu key: CreditsService::apply): else no credit cap nor "ask me past" in credits.
$credited = \App\Lib\Credits\CreditsService::apply((string) ($dataset['workspaceId'] ?? 'default'));
$v = [
    'max_rows' => $pick('max_rows', (int) $limits['max_rows']),
    'max_credits' => $pick('max_credits', (int) $limits['max_credits']),
    'max_credits_monthly' => (int) ($b['max_credits_monthly'] ?? 0),
    'max_cycles' => $pick('max_cycles', (int) $limits['max_passes']),
    'ask_credits' => $pick('ask_credits', (int) $limits['ask_credits']),
    'ask_minutes' => (int) round($pick('ask_seconds', (int) $limits['ask_seconds']) / 60),
    'plateau_tolerance_pct' => $pick('plateau_tolerance_pct', 30),
    // Hosted, a page is reused at most as long as it is kept (PageRetention): an older setting reads as that.
    'cache_ttl_days' => min($pick('cache_ttl_days', (int) ($cacheTtl ?? 7)), (int) ($cacheTtlMax ?? \App\Lib\Harvester\Read\PageRetention::MAX_SETTING)),
];
// The credit cap the search keeps: never below "Ask me past" (SearchLoop::budgeted).
$v['max_credits'] = max($v['max_credits'], $v['ask_credits']);
$n = static fn(int $x): string => number_format($x);
// The run's time limit (TimeLimit): what the next run takes, the default when the search sets none; in hours when whole hours.
$timeLimit = \App\Lib\Harvester\Domain\TimeLimit::ofBudget($b);
[$timeN, $timeUnit] = \App\Lib\Harvester\Domain\TimeLimit::formValue($timeLimit);
$groups = [
    'Size and spend' => [
        ['max_rows', 'Row cap', 1, 'rows'], ...($credited ? [['max_credits', 'Max credits', 1, 'credits']] : []),
        ['max_cycles', 'Max runs', 1, 'runs'],
    ],
    'Ask me first' => [...($credited ? [['ask_credits', 'Past', 1, 'credits'], ['ask_minutes', 'Or past', 1, 'min']] : [['ask_minutes', 'Past', 1, 'min']])],
    'Each month' => $credited ? [['max_credits_monthly', 'Monthly credits', 0, '0 = none']] : [],
    'Reading' => [...($plateauRead ? [['plateau_tolerance_pct', 'Plateau tolerance', 1, '%']] : []), ['cache_ttl_days', 'Reuse saved pages for', 1, 'days', (int) ($cacheTtlMax ?? \App\Lib\Harvester\Read\PageRetention::MAX_SETTING)]],
];
// Hosted, credits include AI wherever they are shown, and the search's credit limits count them that way (LimitCredits).
$hints = [
    'Size and spend' => 'The search stops at a cap. A run also ends at its time limit.' . ($hostedCost ? ' Credits include AI.' : ''),
    'Ask me first' => 'The search asks you before a run would go past these.' . ($hostedCost ? ' Credits include AI.' : ''),
    'Each month' => $hostedCost ? 'AI use is charged in credits from your balance, so the credit limits cover it.' : ($credited ? 'Both reset each month. 0 means no cap.' : 'It resets each month. 0 means no cap.'),
    'Reading' => ($plateauRead ? 'A run ends once that share of seeds finds nothing new. ' : '') . 'A page newer than this is read from its saved copy, not paid for twice; Find more and scheduled repeats read pages fresh.',
];
?>
<div class="ssec" id="ss-limits">
  <h3 class="ssec-h">Limits</h3>
  <?= $card('limits', 'Limits each time it starts') ?>
    <dl class="sum">
      <dt>Rows</dt><dd>up to <span class="n"><?= $n($v['max_rows']) ?></span></dd>
      <?php if ($credited): ?><dt>Credits</dt><dd>up to <span class="n"><?= $n($v['max_credits']) ?></span> · ask me past <span class="n"><?= $n($v['ask_credits']) ?></span></dd><?php endif ?>
      <dt>Time</dt><dd>stops after <span class="n"><?= $h(\App\Lib\Harvester\Domain\TimeLimit::said($timeLimit)) ?></span> · ask me past <span class="n"><?= $n($v['ask_minutes']) ?></span> min</dd>
      <dt>Runs</dt><dd>up to <span class="n"><?= $n($v['max_cycles']) ?></span></dd>
      <dt>Monthly</dt><dd><?php if ($credited): ?><?= $v['max_credits_monthly'] > 0 ? 'up to <span class="n">' . $n($v['max_credits_monthly']) . '</span> credits' : 'no credit cap' ?><?php endif ?><?php if (!$hostedCost): ?><?= $credited ? ' · ' : '' ?><?= $llmCap > 0 ? 'AI up to $' . $h(number_format($llmCap, 2)) : 'no AI cap' ?><?php endif ?></dd>
      <dt>Reading</dt><dd><?php if ($plateauRead): ?>a run ends when <span class="n"><?= (int) $v['plateau_tolerance_pct'] ?></span>% of seeds find nothing new · <?php endif ?>saved pages reused for <span class="n"><?= $n($v['cache_ttl_days']) ?></span> <?= $v['cache_ttl_days'] === 1 ? 'day' : 'days' ?></dd>
    </dl>
    <?= $savedNote('limits', $active ? 'The search uses them from its next run.' : 'Applies from the next run.') ?>
    <form<?= $formAttrs('limits') ?> <?= $hx('/datasets/' . $hid . '/settings') ?>>
      <?= $formHead('Limits each time it starts') ?>
      <input type="hidden" name="group" value="limits">
      <?php foreach ($groups as $legend => $fields): ?>
      <fieldset class="fset">
        <legend><?= $h($legend) ?></legend>
        <div class="fgrid">
          <?php foreach ($fields as $f): [$key, $label, $min, $unit] = $f; $max = $f[4] ?? null; ?>
            <label class="field"><span><?= $h($label) ?></span>
              <span class="unit"><input type="number" name="budget[<?= $h($key) ?>]" min="<?= (int) $min ?>"<?= $max !== null && $max < \App\Lib\Harvester\Read\PageRetention::MAX_SETTING ? ' max="' . (int) $max . '"' : '' ?> step="1" value="<?= (int) $v[$key] ?>" inputmode="numeric"><small><?= $h($unit) ?></small></span>
            </label>
          <?php endforeach ?>
          <?php if ($legend === 'Size and spend'): ?>
          <label class="field"><span>Time limit</span>
            <span class="unit"><input type="number" name="budget[time_limit]" min="1" max="4320" step="1" value="<?= (int) $timeN ?>" inputmode="numeric"><select name="budget[time_unit]" aria-label="Time limit unit"><option value="min"<?= $timeUnit === 'min' ? ' selected' : '' ?>>min</option><option value="h"<?= $timeUnit === 'h' ? ' selected' : '' ?>>h</option></select></span>
          </label>
          <?php endif ?>
          <?php if ($legend === 'Each month' && !$hostedCost): ?>
          <label class="field"><span>LLM cap per month</span>
            <span class="unit"><input type="number" name="budget[llm_budget_monthly_usd]" min="0" step="0.01" value="<?= $h(\App\Lib\Account\Dollars::field($llmCap)) ?>" inputmode="decimal"<?= isset($errors['llm_budget_monthly_usd']) ? ' aria-invalid="true"' : '' ?>><small>$ · 0 = none</small></span>
            <?= $err('llm_budget_monthly_usd') ?>
          </label>
          <?php endif ?>
        </div>
        <p class="hint"><?= $h($hints[$legend]) ?></p>
      </fieldset>
      <?php endforeach ?>
      <p class="hint">These apply each time this search starts: its first start, Find more and each scheduled repeat. A field you haven't set shows the default the next run will use.</p>
      <?= $formActs() ?>
    </form>
  </section>
</div>
