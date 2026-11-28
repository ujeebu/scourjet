<?php
/**
 * SaaS feature placeholder card.
 *
 * Params:
 *   $title  string  — section title (e.g. "Notifications")
 *   $blurb  string  — one-line description of the gated feature
 *
 * Renders a disabled card with an "Available in ScourJet Cloud" tag,
 * the title, and the blurb. Never interactive.
 */
$title = htmlspecialchars($title ?? '', ENT_QUOTES, 'UTF-8');
$blurb = htmlspecialchars($blurb ?? '', ENT_QUOTES, 'UTF-8');
?>
<div class="saas" aria-disabled="true">
  <span class="tag tg">Available in ScourJet Cloud</span>
  <h3><?= $title ?></h3>
  <?php if ($blurb !== ''): ?>
    <p><?= $blurb ?></p>
  <?php endif ?>
</div>
