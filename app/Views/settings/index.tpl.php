<?php
/**
 * Settings — tabbed (Providers / Routing / Data sources / AI limit / Notifications). Tabs are real ?tab=
 * URLs (MPA). The per-tab form lives in _form.tpl.php and submits via HTMX (in
 * place, no full reload) with a no-JS full-POST fallback (the $saved banner).
 *
 * Available: $tab, $settings (keys masked), $saved, and the routing's vars (SettingsController::routingVars)
 */
$tab              = $tab ?? 'providers';
$settings         = $settings ?? [];
$saved            = $saved ?? '';
$errors           = $errors ?? [];
$values           = $values ?? [];
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$tabs = ($isCommunity ?? true)
    ? ['providers' => 'Providers', 'routing' => 'Routing'] + (\App\Controllers\SettingsController::sourcesShown() ? ['sources' => 'Data sources'] : [])
        + ['llm' => 'AI limit', 'notifications' => 'Notifications']
    : ['notifications' => 'Notifications'];
// Self-hosted behind its gate (LocalGate): the admin's password and where the data lives.
if (\App\Lib\Local\LocalSession::signedIn()) { $tabs += ['password' => 'Password', 'data' => 'Your data']; }
$savedMsg = ['llm' => 'AI limit saved.', 'providers' => 'Connection saved.', 'routing' => 'Routing saved.', 'sources' => 'Data sources saved. New plans and runs use them.',
    'notifications' => 'Notification settings saved.'];
?>
<div class="view gpage" data-screen="settings">
  <div class="phead">
    <div>
      <h1>Settings</h1>
      <?php if ($isCommunity ?? true): ?>
      <p>Workspace configuration. Bring your own keys. ScourJet works with any provider and is optimized for Ujeebu out of the box.</p>
      <?php else: ?>
      <p>Where ScourJet tells you about your searches. Your account, balance and invoices are on <a class="btnlink" href="/account">Billing and usage</a>.</p>
      <?php endif ?>
    </div>
  </div>

  <?php if ($saved !== '' && isset($savedMsg[$saved])): /* no-JS fallback success banner */ ?>
    <p class="msg ok" role="status"><?= $h($savedMsg[$saved]) ?></p>
  <?php endif ?>

  <!-- Tab bar (only when there is more than one: the hosted edition has its notifications alone) -->
  <?php if (count($tabs) > 1): ?>
  <nav class="tabrow" aria-label="Settings sections">
    <?php foreach ($tabs as $key => $tlabel): $on = $tab === $key; ?>
      <a href="/settings?tab=<?= $h($key) ?>"<?= $on ? ' aria-current="page"' : '' ?>><?= $h($tlabel) ?></a>
    <?php endforeach ?>
  </nav>
  <?php endif ?>

  <?php include APP_VIEW_PATH . SEP . 'settings' . SEP . '_form.tpl.php'; ?>

  <?php if ($tab === 'providers' && isset($kVersion)) { include APP_VIEW_PATH . SEP . 'settings' . SEP . '_knowledge.tpl.php'; } ?>
</div>
