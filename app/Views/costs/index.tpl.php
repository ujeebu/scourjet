<?php
/**
 * Costs — single-card layout: 4 stat cards, a
 * daily-credits + new-rows-per-pass chart row, and a by-search breakdown (spend by step, CostSteps) +
 * by-provider breakdown, in the sj.css design system.
 *
 * Available: $monthlyTotal, $usedTotal, $avgPerRow, $totalRows, $cyclesRun,
 *            $cyclesComplete, $cyclesLive, $budgetHalts, $byProvider,
 *            $perDataset (each: name,id,used,monthly,lines[label,credits; self-hosted an action's AI: usd instead;
 *            hosted an action whose debit is held: note "not charged yet"]), $hostedTotal (hosted: the searches' credits added up),
 *            $daily ([day,credits]), $entries, $byKey (hosted, API open: each key's month),
 *            $unattributed (self-hosted: data credits no line names a provider for, said apart from the providers),
 *            $creditsApply (false self-hosted without a Ujeebu key or any credit recorded: the page says its spend in dollars,
 *            never a credit figure), $byProviderUsd (self-hosted: each search and page provider's dollars and calls, the
 *            runs' records), $providerUsd (their sum), $dailyUsd ([day, usd]: their dollars a day)
 */
$monthlyTotal = $monthlyTotal ?? 0.0;
$usedTotal    = $usedTotal ?? 0.0;
$avgPerRow    = $avgPerRow ?? 0.0;
$cyclesRun    = $cyclesRun ?? 0;
$cyclesComplete = $cyclesComplete ?? 0;
$cyclesLive   = $cyclesLive ?? 0;
$budgetHalts  = $budgetHalts ?? 0;
$byProvider   = $byProvider ?? [];
$perDataset   = $perDataset ?? [];
$daily        = $daily ?? [];
$projects     = $projects ?? [];
$selected     = $selected ?? '';
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$selectedName = 'All searches';
// Hosted: one balance in credits; no dollars of AI and no "your own model provider" (AiCredits charges AI in credits).
$isHosted = \App\Lib\Account\CostDisplay::hosted();
foreach ($projects as $p) { if (($p['id'] ?? '') === $selected) { $selectedName = (string) $p['name']; } }
$n0 = fn($v): string => number_format((float) $v, 0);
$llmUsd = $llmUsd ?? 0.0;
$usd = static fn($v): string => \App\Lib\Account\Dollars::amount((float) $v);   // the one money formatter: "$0.42", "under $0.01"
// Self-hosted with providers that bill in their own units (no Ujeebu key, no credit recorded): every figure in dollars.
$dollars = !$isHosted && !($creditsApply ?? true);
$byProviderUsd = array_values(array_filter((array) ($byProviderUsd ?? []), static fn($p): bool => is_array($p) && (float) ($p['usd'] ?? 0) > 0));
$providerUsd = (float) ($providerUsd ?? 0.0);

// The passes, in the words of the rest of the app: run, ran to the end, running now; and the passes
// that stopped at a limit (a pass's credit or time limit, the monthly cap).
$passesCard = ['label' => 'Runs', 'value' => $n0($cyclesRun), 'sub' => $n0($cyclesComplete) . ' ran to the end' . ($cyclesLive > 0 ? ' · ' . $n0($cyclesLive) . ' running' : '')];
$limitCard  = ['label' => 'Stopped at a limit', 'value' => $n0($budgetHalts), 'sub' => $budgetHalts === 0 ? 'none so far' : 'credit, time or monthly limits'];
// Hosted: one number in credits (scraping plus AI at the AiCredits formula); no dollars, no LLM budget.
$hostedTotal = \App\Lib\Account\CostDisplay::hosted() ? (int) ($hostedTotal ?? \App\Lib\Account\CostDisplay::totalCredits((float) $usedTotal, (float) $llmUsd)) : null;
$cards = \App\Lib\Account\CostDisplay::hosted() ? [
    ['label' => 'Credits used',      'value' => $hostedTotal !== null ? $n0($hostedTotal) : $n0($usedTotal), 'sub' => 'searches and AI, from your balance'],
    ['label' => 'Credits a row',     'value' => number_format((float) $avgPerRow, 1), 'sub' => ($totalRows ?? 0) > 0 ? 'across ' . $n0($totalRows ?? 0) . ' rows' : 'no rows yet'],
    $passesCard, $limitCard,
] : ($dollars ? [
    ['label' => 'Provider cost',     'value' => $usd($providerUsd), 'sub' => 'search and page providers, at their rates'],
    ['label' => 'LLM cost',          'value' => $usd($llmUsd), 'sub' => 'your model, billed by your provider'],
    ['label' => 'Cost a row',        'value' => ($totalRows ?? 0) > 0 ? $usd(($providerUsd + $llmUsd) / (int) $totalRows) : $usd(0), 'sub' => ($totalRows ?? 0) > 0 ? 'across ' . $n0($totalRows ?? 0) . ' rows' : 'no rows yet'],
    $passesCard, $limitCard,
] : [
    ['label' => 'Credits used',      'value' => $n0($usedTotal), 'sub' => 'data providers, counted and capped'],
    ['label' => 'LLM cost',          'value' => $usd($llmUsd), 'sub' => 'your model, billed by your provider'],
    ['label' => 'Credits a row',     'value' => number_format((float) $avgPerRow, 1), 'sub' => ($totalRows ?? 0) > 0 ? 'across ' . $n0($totalRows ?? 0) . ' rows' : 'no rows yet'],
    $passesCard, $limitCard,
]);

// The daily chart: the providers' dollars a day without credits, else the credits.
if ($dollars) { $daily = array_map(static fn(array $d): array => ['day' => $d['day'], 'credits' => (float) $d['usd']], (array) ($dailyUsd ?? [])); }
$dailyMax = 0.0;
foreach ($daily as $d) { $dailyMax = max($dailyMax, (float) $d['credits']); }

$provTotal = array_sum($byProvider);

// "Where your credits went" must scale to hundreds of projects: biggest spenders first
// (the answer is above the fold), then cap the visible set with a "show all" expander.
usort($perDataset, $dollars
    ? fn($a, $b) => ((float) ($b['providersUsd'] ?? 0) + (float) ($b['llm'] ?? 0)) <=> ((float) ($a['providersUsd'] ?? 0) + (float) ($a['llm'] ?? 0))
    : fn($a, $b) => ((float) ($b['used'] ?? 0)) <=> ((float) ($a['used'] ?? 0)));
$costCap   = 10;      // rows shown before "Show all"
$costScroll = 12;     // longer than this and the list scrolls inside its card
$costTotal = count($perDataset);
// 'engine' is the blended data-provider meter (Ujeebu serp/scrape/extract); 'LLM'
// is the planning/extraction model's token cost. Label them for humans.
// 'engine' is the cost lines' one meter for the data providers a search used (the lines don't say which).
$provLabel = fn(string $p): string => $p === 'engine' ? 'Data providers' : ucfirst($p);
// A line that names a provider of the install shows its icon (ProviderIcons) before the name; 'engine' names none.
$provIcon = static fn(string $p): string => !$isHosted && \App\Lib\Settings\Adapters::exists($p) ? \App\Lib\Settings\ProviderIcons::svg($p) : '';
?>
<div class="view gpage" data-screen="costs">
  <div class="phead">
    <div>
      <h1>Usage</h1>
      <p>Every request is priced before it runs and counted per search<?= $isHosted ? '' : ' and per provider' ?>.<?php if ($selected !== ''): ?> <b>· <?= $h($selectedName) ?></b><?php endif ?></p>
    </div>
    <?php if (!empty($projects)): ?>
      <div id="sj-cost-filter" class="mw filter-mw">
        <button type="button" class="btn ghost sm" id="sj-cost-filter-btn" data-menu data-menu-target="#sj-cost-filter-panel" aria-haspopup="true" aria-expanded="false"><span><?= $h($selectedName) ?></span><span aria-hidden="true">▾</span></button>
        <div class="menu" id="sj-cost-filter-panel" hidden>
          <input id="sj-cost-filter-search" class="fsearch" type="text" placeholder="Find a search" autocomplete="off" aria-label="Find a search">
          <div class="fopts">
            <a href="/usage" class="sj-cost-opt<?= $selected === '' ? ' on' : '' ?>" data-name="all searches"><span>All searches</span></a>
            <?php foreach ($projects as $p): $sel = ($p['id'] ?? '') === $selected; ?>
              <a href="/usage?dataset=<?= $h($p['id']) ?>" class="sj-cost-opt<?= $sel ? ' on' : '' ?>" data-name="<?= $h(mb_strtolower((string) ($p['fullName'] ?? $p['name']))) ?>" title="<?= $h($p['fullName'] ?? $p['name']) ?>"><span><?= $h($p['name']) ?></span></a>
            <?php endforeach ?>
            <div id="sj-cost-opt-empty" class="empty" hidden>No matches.</div>
          </div>
        </div>
      </div>
    <?php endif ?>
  </div>

  <div class="tabrow usage-tabs" role="tablist" aria-label="<?= ta('Usage') ?>">
    <a href="#credits" role="tab" id="usage-tab-credits" aria-controls="usage-credits" aria-selected="true"><?= $h($dollars ? 'Spend' : t('Credits')) ?></a>
    <a href="#storage" role="tab" id="usage-tab-storage" aria-controls="usage-storage" aria-selected="false" tabindex="-1"><?= $h(t('Storage')) ?></a>
  </div>

  <div id="usage-credits" role="tabpanel" aria-labelledby="usage-tab-credits">
  <div class="card panel flush">

    <!-- Stat cards -->
    <div class="metrics">
      <?php foreach ($cards as $c): ?>
        <div class="metric">
          <div class="k"><?= $h($c['label']) ?></div>
          <div class="v n"><?= $h($c['value']) ?></div>
          <div class="s"><?= $h($c['sub']) ?></div>
        </div>
      <?php endforeach ?>
    </div>

    <!-- Monthly LLM budget gauge: spend vs a user-set ceiling (not a fetched balance). Self-hosted only. -->
    <?php $llmMtdUsd = $llmMtdUsd ?? 0.0; $llmBudget = (float) ($llmBudget ?? 0); ?>
    <?php if (!\App\Lib\Account\CostDisplay::hosted()): ?>
    <div class="panel sect">
      <div class="ph tight">
        <h3>LLM budget this month</h3>
        <?php if ($llmBudget > 0): $bpct = min(100, (int) round($llmMtdUsd / $llmBudget * 100)); $over = $llmMtdUsd >= $llmBudget; ?>
          <span class="hint n"><?= $h($usd($llmMtdUsd)) ?> of <?= $h($usd($llmBudget)) ?></span>
        <?php else: ?>
          <a href="/settings?tab=llm" class="btnlink hint">Set a budget →</a>
        <?php endif ?>
      </div>
      <?php if ($llmBudget > 0): ?>
        <div class="bar" role="progressbar" aria-valuenow="<?= $bpct ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?= $bpct ?>%"></i></div>
        <div class="barnote n"><span><?= $bpct ?>% used<?= $over ? ' · new runs blocked until next month or a higher budget' : '' ?></span><span><?= $h($usd(max(0, $llmBudget - $llmMtdUsd))) ?> left</span></div>
      <?php else: ?>
        <p class="hint"><?= $usd($llmMtdUsd) ?> spent on the model this month. Set a monthly budget to cap it and see what's left. We can't read your provider's balance, so the budget is a ceiling you set.</p>
      <?php endif ?>
    </div>
    <?php endif ?>

    <!-- Charts -->
    <div class="split flat sect">
      <div class="panel divr">
        <div class="ph"><h3><?= $dollars ? 'Daily provider cost' : 'Daily credits' ?></h3><span class="hint n">last 14 days</span></div>
        <div class="bars soft">
          <?php foreach ($daily as $d): $hp = $dailyMax > 0 ? max(2, (int) round((float) $d['credits'] / $dailyMax * 100)) : 2; ?>
            <div title="<?= $h($d['day'] . ': ' . ($dollars ? $usd($d['credits']) : $n0($d['credits']) . ' credits')) ?>"><i style="height:<?= $hp ?>%"></i></div>
          <?php endforeach ?>
        </div>
        <div class="barsx n"><span><?= $h($daily[0]['day'] ?? '') ?></span><span><?= $h(end($daily)['day'] ?? '') ?></span></div>
      </div>
      <div class="panel">
        <div class="ph"><h3>New rows per run</h3><span class="hint n"<?= ($perCycleFull ?? '') !== '' ? ' title="' . $h($perCycleFull) . '"' : '' ?>><?= ($perCycleName ?? '') !== '' ? $h(\App\Lib\Harvester\Service\SearchCopy::shorten($perCycleName, 44)) : 'latest search' ?></span></div>
        <?php $perCycleRows = $perCycleRows ?? []; if (empty($perCycleRows)): ?>
          <p class="emptynote">No runs yet. Run a search to see how many new rows each run adds.</p>
        <?php else:
          $pcMax = 0; foreach ($perCycleRows as $pc) { $pcMax = max($pcMax, (int) $pc['newRows']); }
          $pcCount = count($perCycleRows);
          $pcEvery = (int) max(1, ceil($pcCount / 12));   // label at most ~12 passes; the first and last always
          $pcFirst = $perCycleRows[0]; $pcLast = $perCycleRows[$pcCount - 1];
          $pcRows = fn(int $v): string => $n0($v) . ' new ' . ($v === 1 ? 'row' : 'rows');
        ?>
          <div class="cbars<?= $pcCount <= 12 ? ' vals' : '' ?>" role="img" aria-label="<?= $h('New rows per run, ' . $pcCount . ' ' . ($pcCount === 1 ? 'run' : 'runs') . '. Latest: ' . $pcRows((int) $pcLast['newRows'])) ?>">
            <?php foreach ($perCycleRows as $i => $pc): $v = (int) $pc['newRows']; $hp = $pcMax > 0 ? max(2, (int) round($v / $pcMax * 100)) : 2;
              $label = ($i === 0 || $i === $pcCount - 1 || $i % $pcEvery === 0) ? (string) $pc['n'] : ''; ?>
              <div class="cb" title="<?= $h(\App\Lib\Harvester\Service\FirstLook::runName((int) $pc['n']) . ($pc['date'] !== '' ? ', ' . $pc['date'] : '') . ': ' . $pcRows($v)) ?>">
                <span class="ca"><i style="height:<?= $hp ?>%"><b class="cv n"><?= $h($n0($v)) ?></b></i></span>
                <span class="cl n"><?= $h($label) ?></span>
              </div>
            <?php endforeach ?>
          </div>
          <div class="barsx n"><span>Run</span><span><?= $h($pcFirst['date'] === $pcLast['date'] ? $pcFirst['date'] : $pcFirst['date'] . ' to ' . $pcLast['date']) ?></span></div>
        <?php endif ?>
      </div>
    </div>

    <!-- Breakdown: by dataset + by provider -->
    <div class="split wide flat sect">
      <div class="divr">
        <div class="ph bandh"><h3><?= $dollars ? 'Where your spend went' : 'Where your credits went' ?></h3><span class="hint n">by search</span></div>
        <?php if (empty($perDataset)): ?>
          <p class="empty-p">No spend yet. Approve a plan and run a search to see costs here.</p>
        <?php else: ?>
          <?php if ($costTotal > $costCap): ?>
            <div class="costfilter">
              <label class="sr-only" for="sj-cost-list-filter">Filter searches</label>
              <input id="sj-cost-list-filter" type="search" placeholder="Filter searches by name" autocomplete="off">
            </div>
          <?php endif ?>
          <div class="dshead<?= $isHosted ? ' one' : '' ?>"><span>Search</span><span class="num"><?= $dollars ? 'Providers' : 'Credits' ?></span><?php if (!$isHosted): ?><span class="num">LLM</span><?php endif ?></div>
          <div class="costlist<?= $costTotal > $costScroll ? ' scroll' : '' ?>" id="sj-cost-list" data-cap="<?= $costCap ?>">
            <?php foreach ($perDataset as $idx => $p): ?>
              <div class="sj-cost-ds dsrow<?= $isHosted ? ' one' : '' ?>" data-name="<?= $h(mb_strtolower((string) ($p['fullName'] ?? $p['name']))) ?>"<?= $idx >= $costCap ? ' data-cost-extra="1" hidden' : '' ?>>
                <div class="top">
                  <div class="mn">
                    <?php if (!empty($p['deleted'])): ?><span class="dsgone"><?= $h($p['name']) ?></span><?php else: ?><a href="/datasets/<?= $h($p['id']) ?>" title="<?= $h($p['fullName'] ?? $p['name']) ?>"><?= $h($p['name']) ?></a><?php endif ?>
                    <small class="n"><?php if ($dollars): ?><?= $h($usd($p['providersMonthUsd'] ?? 0)) ?> of providers this month<?php else: ?><?= $h($n0($p['monthly'])) ?> credits this month<?= (string) ($p['perRow'] ?? '') !== '' ? ' · ' . $h($p['perRow']) : '' ?><?php endif ?></small>
                  </div>
                  <span class="num n credits"><?= $dollars ? $h($usd($p['providersUsd'] ?? 0)) : $h($n0($p['shown'] ?? $p['used'])) . ' credits' ?></span>
                  <?php if (!$isHosted): ?><span class="num n llm"><?= $h($usd($p['llm'] ?? 0)) ?></span><?php endif ?>
                </div>
                <?php
                  // Each step's share of the search's spend: its credits of the credits, or in dollars its dollars of the dollars.
                  $base = $dollars ? (float) ($p['providersUsd'] ?? 0) + (float) ($p['llm'] ?? 0) : (float) ($p['shown'] ?? $p['used']);
                  foreach ($p['lines'] as $ln):
                    $lw = isset($ln['note']) || $base <= 0 ? 0 : ($dollars ? (isset($ln['usd']) ? max(3, (int) round((float) $ln['usd'] / $base * 100)) : 0)
                      : (!isset($ln['usd']) ? max(3, (int) round((float) $ln['credits'] / $base * 100)) : 0));
                ?>
                  <div class="opline">
                    <div class="nm"><?= $h($ln['label']) ?></div>
                    <div class="bar thin"><i style="width:<?= $lw ?>%"></i></div>
                    <div class="num n"><?= isset($ln['note']) ? $h($ln['note']) : (isset($ln['usd']) ? ((float) $ln['credits'] > 0 ? $h($n0($ln['credits'])) . ' credits and ' : '') . $h($usd($ln['usd'])) : ($dollars && (float) $ln['credits'] <= 0 ? $h($usd(0)) : $h($n0($ln['credits'])) . ' credits')) ?></div>
                  </div>
                <?php endforeach ?>
              </div>
            <?php endforeach ?>
            <p class="empty-p" id="sj-cost-list-empty" hidden>No searches match.</p>
          </div>
          <?php if ($costTotal > $costCap): ?>
            <div class="moreline">
              <button type="button" class="textbtn" id="sj-cost-showall" aria-expanded="false" data-total="<?= $costTotal ?>" data-cap="<?= $costCap ?>">Show all <?= $costTotal ?> searches</button>
            </div>
          <?php endif ?>
          <div class="totalrow">
            <span>Total <small>· <?= $costTotal ?> <?= $costTotal === 1 ? 'search' : 'searches' ?></small></span><span class="num n credits"><?= $dollars ? $h($usd($providerUsd)) : $h($n0($hostedTotal ?? $usedTotal)) . ' credits' ?></span><?php if (!$isHosted): ?><span class="num n llm"><?= $h($usd($llmUsd)) ?></span><?php endif ?>
          </div>
        <?php endif ?>
      </div>

      <div>
        <?php
          // Hosted: every credit is Ujeebu's, so the split that says something is searches and pages
          // against the AI that reads them. Self-hosted: by provider, as the cost lines record it.
          if ($isHosted) {
              $aiShare = max(0, (int) ($hostedTotal ?? 0) - (int) round((float) $usedTotal));
              $byProvider = array_filter(['Searches and pages' => (float) $usedTotal, 'AI' => (float) $aiShare], static fn($v): bool => $v > 0);
              $provTotal = array_sum($byProvider);
          }
        ?>
        <div class="ph bandh"><h3><?= $isHosted ? 'By kind' : 'By provider' ?></h3><span class="hint n"><?= $isHosted ? 'all searches' : 'where it went' ?></span></div>
        <div class="panel">
          <?php if ($dollars): /* the providers' dollars, by provider: credits are no unit of theirs */ ?>
            <?php if ($providerUsd <= 0 && $llmUsd <= 0): ?>
              <p class="hint">No spend yet.</p>
            <?php elseif ($providerUsd > 0): ?>
              <div class="pstack">
                <?php foreach ($byProviderUsd as $i => $pv): ?><i class="pc<?= $i % 5 ?>" style="width:<?= (int) round((float) $pv['usd'] / $providerUsd * 100) ?>%"></i><?php endforeach ?>
              </div>
              <div class="legend">
                <?php foreach ($byProviderUsd as $i => $pv): ?>
                  <div>
                    <span class="sw pc<?= $i % 5 ?>"></span>
                    <b<?= ($ic = $provIcon((string) $pv['adapter'])) !== '' ? ' class="pname"' : '' ?>><?= $ic ?><?= $h($pv['label']) ?></b>
                    <span class="num n"><?= $h($usd($pv['usd'])) ?></span>
                    <span class="pct n"><?= (int) round((float) $pv['usd'] / $providerUsd * 100) ?>%</span>
                  </div>
                <?php endforeach ?>
              </div>
            <?php endif ?>
          <?php elseif ($provTotal <= 0 && ($isHosted || $byProviderUsd === [])): ?>
            <p class="hint">No spend yet.</p>
          <?php elseif ($provTotal > 0): ?>
            <div class="pstack">
              <?php $i = 0; foreach ($byProvider as $prov => $cr): $w = (int) round($cr / $provTotal * 100); ?>
                <i class="pc<?= $i % 5 ?>" style="width:<?= $w ?>%"></i>
              <?php $i++; endforeach ?>
            </div>
            <div class="legend">
              <?php $i = 0; foreach ($byProvider as $prov => $cr): $pct = (int) round($cr / $provTotal * 100); ?>
                <div>
                  <span class="sw pc<?= $i % 5 ?>"></span>
                  <b<?= ($ic = $provIcon((string) $prov)) !== '' ? ' class="pname"' : '' ?>><?= $ic ?><?= $h($provLabel((string) $prov)) ?></b>
                  <span class="num n"><?= $h($n0($cr)) ?> credits</span>
                  <span class="pct n"><?= $pct ?>%</span>
                </div>
              <?php $i++; endforeach ?>
            </div>
          <?php endif ?>
          <?php if (!$dollars && !$isHosted && $byProviderUsd !== []): /* providers that bill in their own units, beside Ujeebu's credits */ ?>
            <div class="legend llmline">
              <?php foreach ($byProviderUsd as $pv): ?>
                <div>
                  <span class="sw pc4"></span>
                  <b<?= ($ic = $provIcon((string) $pv['adapter'])) !== '' ? ' class="pname"' : '' ?>><?= $ic ?><?= $h($pv['label']) ?></b>
                  <span class="num n"><?= $h($usd($pv['usd'])) ?></span>
                  <span class="pct n">total</span>
                </div>
              <?php endforeach ?>
            </div>
          <?php endif ?>
          <?php $unattributed = (float) ($unattributed ?? 0.0); if (!$isHosted && $unattributed >= 0.5): ?>
            <p class="hint">Plus <?= $h($n0($unattributed)) ?> credits with no provider breakdown (earlier runs, a run going on).</p>
          <?php endif ?>
          <?php if ($llmUsd > 0 && !$isHosted): ?>
            <div class="legend llmline">
              <div>
                <span class="sw pc2"></span>
                <b>LLM <small class="hint">· your model</small></b>
                <span class="num n"><?= $h($usd($llmUsd)) ?></span>
                <span class="pct n">total</span>
              </div>
            </div>
          <?php endif ?>
        </div>
        <?php $byKey = $byKey ?? []; if ($isHosted && $byKey !== []): ?>
        <div class="ph bandh"><h3>By key</h3><span class="hint n">this month</span></div>
        <div class="panel">
          <ul class="acct-by keyuse">
            <?php foreach ($byKey as $bk): ?>
              <li><span><?= $h($bk['name']) ?></span><span class="num n"><?= $h($n0($bk['used'])) ?> credits <small class="hint">of <?= $h($n0($bk['monthly'])) ?></small></span></li>
            <?php endforeach ?>
          </ul>
          <p class="hint">What the searches made with each <a href="/account/keys">API key</a> used of its monthly budget.</p>
        </div>
        <?php endif ?>
        <?php if ($isHosted): ?>
        <p class="note-p">Credits used by Ujeebu's APIs for your searches, plus the AI that reads the pages, charged in credits from the same balance. Your balance and invoices are on <a href="/account">Billing and usage</a>.</p>
        <?php elseif ($dollars): ?>
        <p class="note-p">Your search and page providers bill you directly, in their own units: their cost here is what each run's calls came to at their rates. <b>LLM tokens</b> are billed by your own model provider (free if you run a local model).</p>
        <?php else: ?>
        <p class="note-p">Data-provider credits are passed through at cost. ScourJet adds no markup; it only meters and caps them. <b>LLM tokens are separate:</b> billed by your own model provider (free if you run a local model), so they are shown in dollars and are <em>not</em> metered against your credit cap.</p>
        <?php endif ?>
      </div>
    </div>
  </div>
  </div>

  <div id="usage-storage" role="tabpanel" aria-labelledby="usage-tab-storage" hidden>
    <?php include __DIR__ . '/_storage.tpl.php'; ?>
  </div>
</div>

<script>
// The tabs, Credits and Storage: the address's #storage opens Storage (a link, the back button), arrow keys move between
// them. The search picker scopes the credits only, so it shows on Credits only.
(function () {
  var tabs = [].slice.call(document.querySelectorAll('.usage-tabs [role="tab"]'));
  if (!tabs.length) return;
  var picker = document.getElementById('sj-cost-filter');
  function show(panel) {
    tabs.forEach(function (t) {
      var on = t.getAttribute('aria-controls') === panel;
      t.setAttribute('aria-selected', String(on));
      t.tabIndex = on ? 0 : -1;
      document.getElementById(t.getAttribute('aria-controls')).hidden = !on;
    });
    if (picker) picker.hidden = panel !== 'usage-credits';
  }
  function fromAddress() { show(location.hash === '#storage' ? 'usage-storage' : 'usage-credits'); }
  tabs.forEach(function (t, i) {
    t.addEventListener('keydown', function (e) {
      var to = e.key === 'ArrowRight' ? i + 1 : e.key === 'ArrowLeft' ? i - 1 : e.key === 'Home' ? 0 : e.key === 'End' ? tabs.length - 1 : null;
      if (to === null) return;
      e.preventDefault();
      var next = tabs[(to + tabs.length) % tabs.length];
      location.hash = next.getAttribute('href');
      next.focus();
    });
  });
  window.addEventListener('hashchange', fromAddress);
  fromAddress();
}());
// Storage's list: the first rows by size, Show all for the rest, a search box over the whole list, and the sort.
(function () {
  var table = document.getElementById('sj-store-list');
  if (!table) return;
  var body = table.tBodies[0];
  var rows = [].slice.call(body.rows);
  var cap = parseInt(table.getAttribute('data-cap'), 10) || 20;
  var q = document.getElementById('sj-store-q');
  var none = document.getElementById('sj-store-none');
  var all = document.getElementById('sj-store-all');
  var sorts = [].slice.call(document.querySelectorAll('.store-tools [data-sort]'));
  var expanded = false, by = 'size';
  function num(r, k) { var v = r.getAttribute(k); return v === '' || v === null ? Infinity : +v; }
  function order() {
    rows.sort(function (a, b) {
      if (by === 'next') { var x = num(a, 'data-next'), y = num(b, 'data-next'); if (x !== y) return x < y ? -1 : 1; }
      return (num(b, 'data-size') - num(a, 'data-size')) || (a.getAttribute('data-name') < b.getAttribute('data-name') ? -1 : 1);
    });
    rows.forEach(function (r) { body.appendChild(r); });
  }
  function render() {
    var term = (q.value || '').trim().toLowerCase(), shown = 0;
    rows.forEach(function (r, i) {
      var on = term === '' ? (expanded || i < cap) : (r.getAttribute('data-name') || '').indexOf(term) !== -1;
      r.hidden = !on; if (on) shown++;
    });
    none.hidden = shown > 0;
    if (all) {
      all.parentNode.hidden = term !== '';
      all.setAttribute('aria-expanded', String(expanded));
      all.textContent = all.getAttribute(expanded ? 'data-less' : 'data-more');
    }
  }
  function sortBy(b, focus) {
    by = b.getAttribute('data-sort');
    sorts.forEach(function (s) { var on = s === b; s.setAttribute('aria-checked', String(on)); s.tabIndex = on ? 0 : -1; });
    if (focus) b.focus();
    order(); render();
  }
  sorts.forEach(function (b, i) {
    b.addEventListener('click', function () { sortBy(b, false); });
    b.addEventListener('keydown', function (e) {
      var to = e.key === 'ArrowRight' || e.key === 'ArrowDown' ? i + 1 : e.key === 'ArrowLeft' || e.key === 'ArrowUp' ? i - 1 : null;
      if (to === null) return;
      e.preventDefault();
      sortBy(sorts[(to + sorts.length) % sorts.length], true);
    });
  });
  if (all) all.addEventListener('click', function () { expanded = !expanded; render(); });
  q.addEventListener('input', render);
}());
// "Where your credits went": top rows first, a toggle for the rest, and a name filter that
// searches the full list (matches show even when the list is collapsed).
(function () {
  var list = document.getElementById('sj-cost-list');
  if (!list) return;
  var toggle = document.getElementById('sj-cost-showall');
  var filter = document.getElementById('sj-cost-list-filter');
  var empty = document.getElementById('sj-cost-list-empty');
  var rows = list.querySelectorAll('.sj-cost-ds');
  var expanded = false;
  function render() {
    var q = filter ? (filter.value || '').trim().toLowerCase() : '', shown = 0;
    rows.forEach(function (el, i) {
      var match = q === '' ? (expanded || !el.hasAttribute('data-cost-extra')) : (el.getAttribute('data-name') || '').indexOf(q) !== -1;
      el.hidden = !match; if (match) shown++;
    });
    if (empty) empty.hidden = shown > 0;
    if (toggle) {
      toggle.parentNode.hidden = q !== '';
      toggle.setAttribute('aria-expanded', String(expanded));
      toggle.textContent = expanded ? 'Show top ' + toggle.getAttribute('data-cap') : 'Show all ' + toggle.getAttribute('data-total') + ' searches';
    }
  }
  if (toggle) toggle.addEventListener('click', function () { expanded = !expanded; render(); });
  if (filter) filter.addEventListener('input', render);
}());
// Project filter: the menu open/close is shared (data-menu); this only filters the list.
(function () {
  var root = document.getElementById('sj-cost-filter');
  if (!root) return;
  var search = document.getElementById('sj-cost-filter-search');
  var empty = document.getElementById('sj-cost-opt-empty');
  function refilter() {
    var q = (search.value || '').toLowerCase(), shown = 0;
    root.querySelectorAll('.sj-cost-opt').forEach(function (a) {
      var match = (a.getAttribute('data-name') || '').indexOf(q) !== -1;
      a.hidden = !match; if (match) shown++;
    });
    if (empty) empty.hidden = shown > 0;
  }
  search.addEventListener('input', refilter);
  // Each time the menu opens: an empty search box, the full list, and focus in the box.
  // (The shared menu code toggles it on the document after this handler, hence the timeout.)
  var btn = document.getElementById('sj-cost-filter-btn');
  btn.addEventListener('click', function () {
    setTimeout(function () {
      if (btn.getAttribute('aria-expanded') !== 'true') return;
      search.value = ''; refilter(); search.focus();
    }, 0);
  });
}());
</script>
