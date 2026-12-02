<?php
/**
 * Credits (community) — Ujeebu balance + buy/free links + metered usage.
 *
 * Available: $balance (CreditsService::balance shape), $monthlyUsed, $allTimeUsed,
 *            $signupUrl, $pricingUrl, $dashUrl, $others (the install's other search and page providers, by name: they bill
 *            the person directly), $monthlyUsd, $allTimeUsd (what their calls cost, in dollars, the runs' records)
 */
$balance     = $balance ?? ['hasKey' => false];
$monthlyUsed = $monthlyUsed ?? 0.0;
$allTimeUsed = $allTimeUsed ?? 0.0;
$signupUrl   = $signupUrl ?? 'https://ujeebu.com/signup';
$pricingUrl  = $pricingUrl ?? 'https://ujeebu.com/#pricing';
$dashUrl     = $dashUrl ?? 'https://ujeebu.com/dashboard';
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$others      = array_values(array_map('strval', (array) ($others ?? [])));
$usd         = static fn($v): string => \App\Lib\Account\Dollars::amount((float) $v);
// No Ujeebu key and no credit ever metered: the install's providers bill in their own units, said in dollars.
$inDollars   = !($balance['hasKey'] ?? false) && (float) $allTimeUsed <= 0 && $others !== [];
$names       = static fn(array $n): string => count($n) > 1 ? implode(', ', array_slice($n, 0, -1)) . ' and ' . end($n) : (string) ($n[0] ?? '');

$hasKey    = $balance['hasKey'] ?? false;
// Credits reflect the Ujeebu account only (QA-preferred). Other providers don't expose a
// balance API, so they read N/A rather than being summed into a meaningless total.
$remaining = $balance['remaining'] ?? null;
$used      = $balance['used'] ?? null;
$quota     = $balance['quota'] ?? null;
$plan      = $balance['plan'] ?? null;
$stale     = $balance['stale'] ?? false;
$pct       = ($quota && $quota > 0 && $remaining !== null) ? max(0, min(100, (int) round($remaining / $quota * 100))) : 0;
// Ujeebu's icon on the links to Ujeebu (ProviderIcons), beside their words.
$ujIcon    = \App\Lib\Settings\ProviderIcons::svg('ujeebu');
?>
<div class="view gpage" data-screen="credits">
  <div class="phead">
    <div>
      <h1>Credits</h1>
      <p>Bring your own scraping credits. ScourJet meters and caps every run, and your provider bills you directly, at cost, with no markup.</p>
    </div>
    <a class="btn" href="<?= $h($pricingUrl) ?>" target="_blank" rel="noopener"><?= $ujIcon ?>Buy credits on Ujeebu</a>
  </div>

  <?php if (!$hasKey && $others !== []): ?>
    <!-- Other providers connected, no Ujeebu key: they bill directly; their balances are checked in Settings -->
    <div class="card panel stk">
      <h3><?= $h($names($others)) ?> <?= count($others) > 1 ? 'bill' : 'bills' ?> you directly</h3>
      <p class="hint">Check <?= count($others) > 1 ? 'their balances' : 'its balance' ?> in Settings. What <?= count($others) > 1 ? 'their' : 'its' ?> calls cost is in Usage.</p>
      <div class="actions">
        <a class="btn ghost" href="/settings?tab=providers">Check balances</a>
        <a class="btn ghost" href="/usage">See usage</a>
      </div>
    </div>
  <?php elseif (!$hasKey): ?>
    <!-- No key: connect / free-key prompt -->
    <div class="card panel stk">
      <h3>Connect a scraping provider to see your balance</h3>
      <p class="hint">ScourJet is optimized for Ujeebu. Grab a free key to get started, then paste it in Settings. Your live credit balance shows up here and in the top bar.</p>
      <div class="actions">
        <a class="btn" href="<?= $h($signupUrl) ?>" target="_blank" rel="noopener"><?= $ujIcon ?>Get a free Ujeebu key →</a>
        <a class="btn ghost" href="/settings?tab=providers">I already have a key</a>
      </div>
    </div>
  <?php else: ?>
    <!-- Balance card -->
    <div class="card panel stk">
      <div class="balrow">
        <div class="bigno n"><?= $remaining !== null ? $h(number_format($remaining)) : 'N/A' ?></div>
        <div class="hint nomg">credits left<?= $plan ? ' · ' . $h($plan) . ' plan' : '' ?></div>
        <?php if ($stale): ?><span class="msg warn bare" role="alert">Couldn't read the balance just now. This is the last one we saw.</span><?php endif ?>
      </div>
      <?php if ($quota): ?>
        <div>
          <div class="bar" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100"><i style="width:<?= $pct ?>%"></i></div>
          <div class="barnote n"><span><?= $used !== null ? $h(number_format($used)) . ' used' : '' ?></span><span><?= $h(number_format($quota)) ?> total</span></div>
        </div>
      <?php endif ?>
      <div class="links">
        <a class="btnlink pname" href="<?= $h($dashUrl) ?>" target="_blank" rel="noopener"><?= $ujIcon ?>Ujeebu dashboard →</a>
        <a class="btnlink" href="/settings?tab=providers">Manage keys</a>
      </div>
    </div>
  <?php endif ?>

  <!-- Metered usage in ScourJet -->
  <div class="stk">
    <h3>Metered in ScourJet</h3>
    <div class="card panel flush metrics">
      <?php if ($inDollars): ?>
      <div class="metric">
        <div class="v n"><?= $h($usd($monthlyUsd ?? 0)) ?></div>
        <div class="s">provider cost this month</div>
      </div>
      <div class="metric">
        <div class="v n"><?= $h($usd($allTimeUsd ?? 0)) ?></div>
        <div class="s">provider cost all time</div>
      </div>
      <?php else: ?>
      <div class="metric">
        <div class="v n"><?= $h(number_format($monthlyUsed, 0)) ?></div>
        <div class="s">credits used this month</div>
      </div>
      <div class="metric">
        <div class="v n"><?= $h(number_format($allTimeUsed, 0)) ?></div>
        <div class="s">credits used all time</div>
      </div>
      <?php endif ?>
    </div>
    <?php if ($others === []): ?>
    <p class="hint">Other providers are supported too: add their keys in Settings. ScourJet never marks up provider costs; it only meters and caps them per dataset.</p>
    <?php endif ?>
  </div>
</div>
