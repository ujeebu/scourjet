<?php
/**
 * Setup, Behaviour: Schedule (its repeats), Reading pages (fill in missing details), each a card with its own form, and
 * Providers: the install's routing every search runs on (self-hosted: Settings, Routing, each connection with its icon:
 * ProviderIcons; hosted: Ujeebu), read only. The schedule is not read by a
 * pass, so it saves with no question while one runs. No "After each run" card: nothing sends a
 * search's rows anywhere yet, so a webhook is not offered (a search's stored `delivery` is kept as
 * it is, and nothing reads it but LogRedactor). Nor "Skip a repeat when nothing changed": no repeat reads
 * schedule.skip_no_drift (kept as stored). Included by _details_setup.tpl.php (shares its
 * variables and helpers).
 */
$enrichOff = (string) (($dataset['sources'] ?? [])['enrich'] ?? 'auto') === 'off';
$sched     = (array) ($dataset['schedule'] ?? []);
$schedOn   = !empty($sched['enabled']);
$freq      = (string) ($sched['frequency'] ?? 'weekly');
$schedTime = (string) ($sched['time'] ?? '09:00');
$freqNames = ['daily' => 'daily', 'weekly' => 'weekly', 'monthly' => 'monthly'];
?>
<div class="ssec" id="ss-behaviour">
  <h3 class="ssec-h">Behaviour</h3>
  <?= $card('runs', 'Schedule') ?>
    <dl class="sum">
      <dt>Repeats</dt><dd><?= $schedOn ? $h(ucfirst($freqNames[$freq] ?? $freq)) . ' at ' . $h($schedTime) . ' UTC' : 'Not on a schedule' ?></dd>
      <?php if (is_array($refreshEstimate ?? null) && (int) $refreshEstimate['pages'] > 0): $re = $refreshEstimate; ?>
        <?php /* A repeat is a refresh (refresh_core): what one is expected to cost, from the search's own last runs, before it is set. */ ?>
        <dt>Each repeat</dt><dd class="wrap"><?= $h('Reads its ' . number_format((int) $re['pages']) . ((int) $re['pages'] === 1 ? ' source page' : ' source pages') . ' again'
          . ($re['credits'] !== null ? ', about ' . number_format((int) $re['credits']) . ' credits' . ($re['ai_usd'] !== null ? ' and $' . number_format((float) $re['ai_usd'], 2) . ' of AI' : '') : '')
          . ', then looks for more within its limit of ' . number_format((int) $re['cap_credits']) . ' credits'
          . ($re['last_credits'] !== null ? '. The last refresh took ' . number_format((int) round((float) $re['last_credits'])) . ' credits.' : '.')) ?></dd>
      <?php endif ?>
    </dl>
    <?= $savedNote('runs', 'The schedule is set.') ?>
    <form<?= $formAttrs('runs') ?> <?= $hx('/datasets/' . $hid . '/settings') ?>>
      <?= $formHead('Schedule') ?>
      <input type="hidden" name="group" value="runs">
      <fieldset class="fset">
        <legend>Repeat</legend>
        <input type="hidden" name="schedule[present]" value="1">
        <label><input type="checkbox" name="schedule[enabled]" value="1" data-reveal-toggle="setup-sched"<?= $schedOn ? ' checked' : '' ?>> Run this search again on a schedule</label>
        <div id="setup-sched" class="fsub"<?= $schedOn ? '' : ' hidden' ?>>
          <div class="seg" role="radiogroup" aria-label="How often">
            <?php foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $fk => $fl): ?>
              <label><input type="radio" name="schedule[frequency]" value="<?= $fk ?>"<?= $freq === $fk ? ' checked' : '' ?>> <?= $fl ?></label>
            <?php endforeach ?>
          </div>
          <label class="field inline-field"><span>At (UTC)</span>
            <select name="schedule[time]"><?php foreach (['00:00', '06:00', '09:00', '12:00', '18:00', '22:00'] as $t): ?><option value="<?= $t ?>"<?= $schedTime === $t ? ' selected' : '' ?>><?= $t ?></option><?php endforeach ?></select>
          </label>
        </div>
      </fieldset>
      <?= $formActs() ?>
    </form>
  </section>

  <?php if (\App\Lib\Engine\DataApi\ApiTerms::on() && \App\Lib\Engine\DataApi\DataApis::on()):
    // How the rows will be used (data_api_terms): a data API whose own terms this does not fit is not read (Engine\DataApi\DataUse).
    $dataUse = \App\Lib\Engine\DataApi\DataUse::valid(($dataset['output'] ?? [])[\App\Lib\Engine\DataApi\DataUse::KEY] ?? null); ?>
  <?= $card('use', 'Use of the data') ?>
    <dl class="sum">
      <dt>Rows</dt><dd><?= $h(\App\Lib\Engine\DataApi\DataUse::LABELS[$dataUse]) ?></dd>
    </dl>
    <?= $savedNote('use') ?>
    <form<?= $formAttrs('use') ?> <?= $hx('/datasets/' . $hid . '/settings') ?>>
      <?= $formHead('Use of the data') ?>
      <input type="hidden" name="group" value="use">
      <fieldset class="fset">
        <legend>How the rows will be used</legend>
        <?php foreach (\App\Lib\Engine\DataApi\DataUse::LABELS as $uk => $ul): ?>
        <label><input type="radio" name="data_use" value="<?= $h($uk) ?>"<?= $dataUse === $uk ? ' checked' : '' ?>> <?= $h($ul) ?></label>
        <?php endforeach ?>
        <p class="hint">Some data APIs allow only some uses: where theirs don't fit, the pages are read instead.</p>
      </fieldset>
      <?= $formActs() ?>
    </form>
  </section>
  <?php endif ?>

  <?= $card('reading', 'Reading pages') ?>
    <dl class="sum">
      <dt>Missing details</dt><dd><?= $enrichOff ? 'Off: the listing only' : 'Auto: a row\'s own page is opened when a phone, email or address is missing' ?></dd>
    </dl>
    <?= $savedNote('reading') ?>
    <form<?= $formAttrs('reading') ?> <?= $hx('/datasets/' . $hid . '/settings') ?>>
      <?= $formHead('Reading pages') ?>
      <input type="hidden" name="group" value="reading">
      <fieldset class="fset">
        <legend>Fill in missing details</legend>
        <label><input type="radio" name="enrich" value="auto"<?= $enrichOff ? '' : ' checked' ?>> Auto: open a row's own page when a phone, email or address is missing</label>
        <label><input type="radio" name="enrich" value="off"<?= $enrichOff ? ' checked' : '' ?>> Off: use the listing only</label>
      </fieldset>
      <?= $formActs() ?>
    </form>
  </section>

  <?php if (\App\Lib\Account\Edition::isHosted()): /* hosted: every pass reads through Ujeebu (HostedEnvironment::providerSelection), so there is nothing to choose */ ?>
  <?= $card('providers', 'Providers', false) ?>
    <dl class="sum">
      <dt>Providers</dt><dd>Ujeebu, for every search</dd>
    </dl>
  </section>
  <?php else: ?>
  <?= $card('providers', 'Providers', false) ?>
    <dl class="sum">
      <?php foreach ((array) ($routingRoles ?? []) as $rr): $conns = (array) ($rr['conns'] ?? []); ?>
      <dt><?= $h($rr['role'] ?? '') ?></dt>
      <dd><?= $conns === [] ? 'none' : implode(', ', array_map(static fn(array $c): string => '<span class="pname">'
          . \App\Lib\Settings\ProviderIcons::svg((string) $c['adapter'], (string) $c['base_url']) . $h($c['label']) . '</span>', $conns)) ?></dd>
      <?php endforeach ?>
    </dl>
    <p class="hint">Every search of this install runs on the same providers, in this order: <a href="/settings?tab=routing">Settings, Routing</a>.</p>
  </section>
  <?php endif ?>
</div>
