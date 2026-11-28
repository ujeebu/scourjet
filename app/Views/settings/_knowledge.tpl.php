<?php
/**
 * "Tool knowledge" card (#sj-knowledge) - version, last sync and counts of the Ujeebu
 * site/recipe knowledge in use, with Update now (HTMX swap, no-JS full POST fallback).
 *
 * Vars: $kVersion, $kSyncedAt (?string), $kCounts {sites,recipes,search,blocked}, $kResult (?array from KnowledgeSync::run,
 * or needs_key), $kSyncs (bool: the install syncs the full list, KnowledgeSync::allowed; without a Ujeebu key it keeps the
 * guides it ships with, and the card offers no update).
 */
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$kCounts = $kCounts ?? ['sites' => 0, 'recipes' => 0, 'search' => 0, 'blocked' => 0];
$kResult = $kResult ?? null;
$kSyncs = $kSyncs ?? true;
$ch = $kResult['changes'] ?? [];
$parts = [];
foreach ([
    ['sites_added', 'site added', 'sites added'],
    ['sites_removed', 'site removed', 'sites removed'],
    ['status_changed', 'status changed', 'status changed'],
    ['recipes_added', 'recipe added', 'recipes added'],
    ['recipes_removed', 'recipe removed', 'recipes removed'],
] as [$key, $one, $many]) {
    $n = count($ch[$key] ?? []);
    if ($n > 0) { $parts[] = $n . ' ' . ($n === 1 ? $one : $many); }
}
?>
<section id="sj-knowledge" class="card sj-knowledge">
  <h3>Tool knowledge</h3>
  <p class="hint">ScourJet reads Ujeebu's list of supported sites and recipes so searches use the right tool for each site. <a href="https://ujeebu.com/scrape/sites" target="_blank" rel="noopener">See the list</a></p>
  <dl class="kv">
    <dt>Version</dt><dd><?= $h($kVersion ?? '') ?></dd>
    <dt>Last sync</dt><dd><?= ($kSyncedAt ?? null) ? $h($kSyncedAt) : 'Bundled snapshot' ?></dd>
    <dt>Covers</dt><dd><?= $h($kCounts['sites']) ?> sites &middot; <?= $h($kCounts['recipes']) ?> recipes &middot; <?= $h($kCounts['search']) ?> site searches &middot; <?= $h($kCounts['blocked']) ?> blocked</dd>
  </dl>
  <?php if (!$kSyncs): ?>
    <p class="hint">These are the site guides ScourJet ships with. The full list syncs every day once you add your Ujeebu key.</p>
  <?php endif ?>
  <?php if ($kResult !== null): ?>
    <?php if (!empty($kResult['needs_key'])): ?>
      <p class="msg warn" role="status">Nothing was updated: the full list of site guides syncs once you add your Ujeebu key.</p>
    <?php elseif (!empty($kResult['ok'])): ?>
      <p class="msg ok" role="status"><?= $parts ? $h(ucfirst(implode(', ', $parts))) . '.' : 'Already up to date. Nothing changed.' ?></p>
    <?php else: ?>
      <p class="msg err" role="alert"><b>Update failed:</b> <?= $h(rtrim((string) ($kResult['error'] ?? 'unknown error'), '.')) ?>. The previous copy is still in use.</p>
    <?php endif ?>
  <?php endif ?>
  <?php if ($kSyncs): ?>
  <form method="post" action="/settings/knowledge/sync" hx-post="/settings/knowledge/sync" hx-target="#sj-knowledge" hx-swap="outerHTML">
    <button type="submit" class="btn ghost" data-busy="Updating…">Update now</button>
  </form>
  <?php endif ?>
</section>
