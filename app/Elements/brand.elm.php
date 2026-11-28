<?php
/**
 * The brand in a top bar (app, sign-in, landing): one link home holding the mark, the wordmark,
 * "by ujeebu" and the Beta tag. "by ujeebu" is part of the brand, not a link of its own: it sat
 * flush against the wordmark as a link to ujeebu.com and took clicks meant for home. Ujeebu's site
 * is linked from the footer ("ScourJet is made by Ujeebu.") and the Account menu. Below 481 px the
 * lockup is left out and the tag stays beside the wordmark (under it below 381 px, hosted.css).
 *
 * Params:
 *   $lockup  'img' (Ujeebu's logo, hosted), 'text' ("by ujeebu", self-hosted), or '' (none)
 *   $beta    bool  the Beta tag
 *   $home    string where the brand links (default '/'; a public page in French links to /fr/)
 */
$lockup = (string) ($lockup ?? '');
$beta   = (bool) ($beta ?? false);
$home   = (string) ($home ?? '/');
?>
<a class="logo brand" href="<?= htmlspecialchars($home, ENT_COMPAT, 'UTF-8') ?>"><svg viewBox="0 0 120 120" aria-hidden="true"><path class="logo-wedge" d="M60 60 L60 10 A50 50 0 0 1 103.3 35 Z"/><circle class="logo-ring" cx="60" cy="60" r="50" stroke-width="10"/><circle class="logo-ring" cx="60" cy="60" r="28" stroke-width="8"/><circle class="logo-dot" cx="60" cy="60" r="9"/></svg><span class="wm">scourjet</span><?php
  if ($lockup === 'img'): ?><span class="by-uj lockup">by <img class="uj-logo" src="/img/ujeebu-logo.png" alt="Ujeebu" width="59" height="14"></span><?php
  elseif ($lockup === 'text'): ?><span class="by-uj">by ujeebu</span><?php endif;
  if ($beta): ?><span class="beta-tag" title="<?= ta('ScourJet is in beta') ?>"><?= th('Beta') ?></span><?php endif ?></a>
