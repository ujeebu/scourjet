<?php
/**
 * Billing page - gated behind ScourJet Cloud.
 *
 * Available (injected by SettingsController::billing()):
 *   $isCommunity  bool  — true in community edition (always for now)
 */
$isCommunity = $isCommunity ?? true;
?>
<div class="view gpage" data-screen="billing">
  <div class="phead">
    <div>
      <h1>Billing</h1>
      <p>Pay-as-you-go credit, no subscriptions. The Community edition is self-hosted and free: you pay providers directly with your own keys.</p>
    </div>
  </div>

  <?= $this->element('saas_placeholder', [
      'title' => 'Billing',
      'blurb' => 'Usage-based billing and invoices are part of ScourJet Cloud.',
  ], null, true) ?>
</div>
