<?php
/**
 * Searches: one row per search with its state, schedule, what it spent, rows and last activity.
 *
 * Available: $searches (SearchListing rows), $q (the current filter), $status ('' all, 'running': the
 * searches planning or running now, where the top bar's "2 running" leads), $runningN (how many).
 */
$searches = $searches ?? [];
$q        = $q ?? '';
$status   = $status ?? '';
$runningN = (int) ($runningN ?? 0);
$qs = static fn(array $p): string => ($p = array_filter($p, static fn($v): bool => $v !== '')) === [] ? '' : '?' . http_build_query($p);
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="view searches" data-screen="searches">
  <div class="shead">
    <h1>Searches</h1>
    <nav class="seg sstatus" aria-label="Show searches">
      <a href="/searches<?= $h($qs(['q' => $q])) ?>"<?= $status === '' ? ' aria-current="page"' : '' ?>>All</a>
      <a href="/searches<?= $h($qs(['status' => 'running', 'q' => $q])) ?>"<?= $status === 'running' ? ' aria-current="page"' : '' ?>>Running <span class="n"><?= number_format($runningN) ?></span></a>
    </nav>
    <form method="get" action="/searches" class="sfilter" role="search">
      <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= $h($status) ?>"><?php endif ?>
      <label class="sr-only" for="searchQ">Filter searches</label>
      <input id="searchQ" type="search" name="q" value="<?= $h($q) ?>" placeholder="Filter by name or what you asked for" autocomplete="off">
    </form>
    <a class="btn primary" href="/">New search</a>
  </div>

  <?php if ($searches === []): ?>
    <p class="sempty"><?= match (true) {
        $status === 'running' && $q !== '' => 'No running search matches "' . $h($q) . '". <a href="/searches' . $h($qs(['q' => $q])) . '">All searches</a>',
        $status === 'running' => 'No search is running now. <a href="/searches">All searches</a>',
        $q !== '' => 'No searches match "' . $h($q) . '".',
        default => 'No searches yet. Describe what you want to find and rows will start arriving.',
    } ?></p>
  <?php else: ?>
    <div class="slist">
      <?php foreach ($searches as $s) { include __DIR__ . '/_row.tpl.php'; } ?>
    </div>
  <?php endif ?>
</div>
