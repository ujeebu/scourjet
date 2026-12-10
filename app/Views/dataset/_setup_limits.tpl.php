<?php
/**
 * Setup, Limits: the hard caps, the approval threshold, the monthly caps, plateau tolerance and
 * page reuse, as a few plain lines; Edit opens the fields. Plateau tolerance only for a search engine v1 runs: engine v2's
 * action loop replaces v1's rounds and their tolerance (Engine\Run\ActionLoop, its own stop rules), so it is no option there. Saved on the dataset's budget, which
 * the next run reads; while a pass runs, they save with no question, as From the next pass (the
 * search running now takes them from its next decision): a limit never needs a start over
 * (ApplyChange). Included by _details_setup.tpl.php (shares its variables and helpers).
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
    'ask_credits' => $pick('ask_credits', (int) $limits['ask_credits']),
    'plateau_tolerance_pct' => $pick('plateau_tolerance_pct', 30),
    // Hosted, a page is reused at most as long as it is kept (PageRetention): an older setting reads as that.
    'cache_ttl_days' => min($pick('cache_ttl_days', (int) ($cacheTtl ?? 7)), (int) ($cacheTtlMax ?? \App\Lib\Harvester\Read\PageRetention::MAX_SETTING)),
];
// The search's credit budget: it asks there before going on, its cap never below it (SearchLoop::budgeted). One field.
$v['credits'] = $v['ask_credits'];
$n = static fn(int $x): string => number_format($x);
// Rows and credits the person may leave without a limit (SearchState::NO_ROW_LIMIT, NO_CREDIT_LIMIT); time always has one.
$liftKey = ['max_rows' => \App\Lib\Harvester\Domain\SearchState::NO_ROW_LIMIT, 'credits' => \App\Lib\Harvester\Domain\SearchState::NO_CREDIT_LIMIT];
$lifted = array_map(static fn(string $k): bool => !empty($b[$k]), $liftKey);
// The run's time limit (TimeLimit): what the next run takes, the default when the search sets none; in hours when whole hours.
$timeLimit = \App\Lib\Harvester\Domain\TimeLimit::ofBudget($b);
[$timeN, $timeUnit] = \App\Lib\Harvester\Domain\TimeLimit::formValue($timeLimit);
$groups = [
    // The search's limits are the person's three: its rows, its credits and its time limit (below), nothing else.
    'Size and spend' => [['max_rows', 'Rows', 1, 'rows'], ...($credited ? [['credits', 'Credits', 1, 'credits']] : [])],
    'Each month' => $credited ? [['max_credits_monthly', 'Credits', 0, 'credits']] : [],
    'Reading' => [...($plateauRead ? [['plateau_tolerance_pct', 'Plateau tolerance', 1, '%']] : []), ['cache_ttl_days', 'Reuse saved pages for', 1, 'days', (int) ($cacheTtlMax ?? \App\Lib\Harvester\Read\PageRetention::MAX_SETTING)]],
];
// Hosted, credits include AI wherever they are shown, and the search's credit limits count them that way (LimitCredits).
$hints = [
    'Size and spend' => 'It stops at ' . ($lifted['max_rows'] ? 'its time limit' : 'its row cap or time limit')
        . (!$credited ? '.' : ($lifted['credits'] ? ($hostedCost ? ', or when your plan\'s credits run out.' : '.') : ', and asks you before going past its credits.' . ($hostedCost ? ' Credits include AI.' : ''))),
    'Each month' => $hostedCost ? 'AI use is charged in credits from your balance, so the credit limits cover it. 0 means no cap.' : ($credited ? 'Both reset each month. 0 means no cap.' : 'It resets each month. 0 means no cap.'),
    'Reading' => ($plateauRead ? 'A run ends once that share of seeds finds nothing new. ' : '') . 'A page newer than this is read from its saved copy, not paid for twice; Find more and scheduled repeats read pages fresh.',
];
?>
<div class="ssec" id="ss-limits">
  <h3 class="ssec-h">Limits</h3>
  <?= $card('limits', 'Limits each time it starts') ?>
    <dl class="sum">
      <dt>Rows</dt><dd><?php if ($lifted['max_rows']): ?>no limit<?php else: ?>up to <span class="n"><?= $n($v['max_rows']) ?></span><?php endif ?></dd>
      <?php if ($credited): ?><dt>Credits</dt><dd><?php if ($lifted['credits']): ?>no limit<?= $hostedCost ? ', as far as your plan\'s credits go' : '' ?><?php else: ?>up to <span class="n"><?= $n($v['credits']) ?></span>, then asks you<?php endif ?></dd><?php endif ?>
      <dt>Time</dt><dd>stops after <span class="n"><?= $h(\App\Lib\Harvester\Domain\TimeLimit::said($timeLimit)) ?></span></dd>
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
        <div class="lrows">
          <?php foreach ($fields as $f): [$key, $label, $min, $unit] = $f; $max = $f[4] ?? null; $lift = $liftKey[$key] ?? null; $fid = 'lim-' . $key; ?>
          <div class="lrow">
            <label class="lrow-l" for="<?= $h($fid) ?>"><?= $h($label) ?></label>
            <span class="lrow-v"><input id="<?= $h($fid) ?>" type="text" name="budget[<?= $h($key) ?>]" value="<?= $n((int) $v[$key]) ?>" inputmode="numeric" autocomplete="off"><small><?= $h($unit) ?></small></span>
            <?php if ($lift !== null): ?><label class="lim-none"><input type="hidden" name="budget[<?= $h($lift) ?>]" value="0"><input type="checkbox" name="budget[<?= $h($lift) ?>]" value="1"<?= $lifted[$key] ? ' checked' : '' ?>> No limit</label><?php else: ?><span></span><?php endif ?>
          </div>
          <?php endforeach ?>
          <?php if ($legend === 'Size and spend'): ?>
          <div class="lrow">
            <label class="lrow-l" for="lim-time">Time</label>
            <span class="lrow-v"><input id="lim-time" type="number" name="budget[time_limit]" min="1" max="4320" step="1" value="<?= (int) $timeN ?>" inputmode="numeric"><select name="budget[time_unit]" aria-label="Time limit unit"><option value="min"<?= $timeUnit === 'min' ? ' selected' : '' ?>>min</option><option value="h"<?= $timeUnit === 'h' ? ' selected' : '' ?>>h</option></select></span>
            <span></span>
          </div>
          <?php endif ?>
          <?php if ($legend === 'Each month' && !$hostedCost): ?>
          <div class="lrow">
            <label class="lrow-l" for="lim-llm">AI ($)</label>
            <span class="lrow-v"><input id="lim-llm" type="number" name="budget[llm_budget_monthly_usd]" min="0" step="0.01" value="<?= $h(\App\Lib\Account\Dollars::field($llmCap)) ?>" inputmode="decimal"<?= isset($errors['llm_budget_monthly_usd']) ? ' aria-invalid="true"' : '' ?>></span>
            <span></span>
          </div>
          <?= $err('llm_budget_monthly_usd') ?>
          <?php endif ?>
        </div>
        <p class="hint"><?= $h($hints[$legend]) ?></p>
      </fieldset>
      <?php endforeach ?>
      <?= $formActs() ?>
    </form>
  </section>
</div>
