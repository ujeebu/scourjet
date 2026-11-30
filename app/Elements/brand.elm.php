<?php
/**
 * The brand in a top bar (app, sign-in, landing, public pages): one link home holding the logo (the emblem and the
 * wordmark "ScourJet", drawn by App\Lib\Logo), "by ujeebu" and the Beta tag. "by ujeebu" is part of the brand, not a
 * link of its own: it sat flush against the wordmark as a link to ujeebu.com and took clicks meant for home. Ujeebu's
 * site is linked from the footer ("ScourJet is made by Ujeebu.") and the Account menu. Below 481 px the lockup is left
 * out and the tag goes under the wordmark in the app's bar (on the sign-in pages below 381 px; hosted.css). The emblem
 * names the brand for screen readers; the wordmark is drawn, not text.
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
<a class="logo brand" href="<?= htmlspecialchars($home, ENT_COMPAT, 'UTF-8') ?>"><?= \App\Lib\Logo::lockup() ?><?php
  if ($lockup === 'img'): ?><span class="by-uj lockup">by <img class="uj-logo" src="/img/ujeebu-logo.png" alt="Ujeebu" width="59" height="14"></span><?php
  elseif ($lockup === 'text'): ?><span class="by-uj">by ujeebu</span><?php endif;
  if ($beta): ?><span class="beta-tag" title="<?= ta('ScourJet is in beta') ?>"><?= th('Beta') ?></span><?php endif ?></a>
