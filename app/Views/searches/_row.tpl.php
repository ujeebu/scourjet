<?php
/**
 * One row of the Searches list. A search that is planning or running refreshes just this
 * row every 5s (GET /searches/{id}/row), except while its actions menu is open; a finished one
 * carries no polling.
 *
 * What the search spent goes under its name and state, in its page's header words (SpendSummary through SpendRoot), and
 * a running one's row refreshes it with the rest ("so far").
 *
 * Available: $s (a SearchListing row).
 */
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$when = static function (string $iso): string {
    if ($iso === '') { return ''; }
    try { return (new \DateTimeImmutable($iso))->format('M j, H:i'); } catch (\Throwable) { return ''; }
};
$id = rawurlencode($s['id']);
$menuId = 'menu-' . preg_replace('/[^a-z0-9]/i', '', $s['id']);
// The poll skips its turn while the row's menu is open (sj.js: data-poll-unless-open; a trigger
// filter would need eval, which the page's CSP refuses, so the row never refreshed).
$poll = $s['active'] ? ' hx-get="/searches/' . $h($id) . '/row" hx-trigger="every 5s" data-poll-unless-open="#' . $h($menuId) . '" hx-swap="outerHTML"' : '';
?>
<div class="srow" data-search-id="<?= $h($s['id']) ?>"<?= $poll ?>>
  <a class="t" href="/datasets/<?= $h($id) ?>">
    <b title="<?= $h($s['fullName'] ?? $s['name']) ?>"><?= $h($s['label'] ?? $s['name']) ?></b>
    <small><span class="st <?= $h($s['pillClass']) ?>"><?= $h($s['pill']) ?></span><?php if ($s['step'] !== null): ?><span class="meta"><?= $h($s['step']['label']) ?></span><?php $step = $s['step']; include __DIR__ . '/../dataset/_plan_steps.tpl.php'; ?><?php endif ?><?php if ($s['schedule'] !== ''): ?><span class="meta"><?= $h($s['schedule']) ?></span><?php endif ?></small>
    <?php if (($s['spend'] ?? '') !== ''): ?><small class="t-spend" data-search-spend><?= $h($s['spend']) ?></small><?php endif ?>
  </a>
  <span class="num n col-rows"><?= number_format($s['rows']) ?> rows</span>
  <span class="num col-when hide-sm"><?= $h($when($s['activityAt'])) ?></span>
  <span class="mw">
    <button class="circ sm" type="button" data-menu data-menu-target="#<?= $h($menuId) ?>" aria-haspopup="true" aria-expanded="false" aria-label="Actions for <?= $h($s['label'] ?? $s['name']) ?>" title="Actions">
      <svg viewBox="0 0 16 16" fill="currentColor" aria-hidden="true"><circle cx="3.5" cy="8" r="1.4"/><circle cx="8" cy="8" r="1.4"/><circle cx="12.5" cy="8" r="1.4"/></svg>
    </button>
    <div class="menu" id="<?= $h($menuId) ?>" hidden>
      <a href="/datasets/<?= $h($id) ?>">Open</a>
      <?php if ($s['canPause']): ?>
        <form method="post" action="/datasets/<?= $h($id) ?>/search/pause"><button type="submit" data-busy="Pausing…">Pause</button></form>
      <?php endif ?>
      <?php if ($s['canStop']): ?>
        <form method="post" action="/datasets/<?= $h($id) ?>/search/stop"><button type="submit" data-busy="Stopping…">Stop</button></form>
      <?php endif ?>
      <hr>
      <form method="post" action="/datasets/<?= $h($id) ?>/delete" data-confirm="Delete this search and its rows? This can't be undone." data-confirm-title="Delete search" data-confirm-variant="danger" data-confirm-ok="Delete"><button type="submit" data-busy="Deleting…">Delete</button></form>
    </div>
  </span>
</div>
