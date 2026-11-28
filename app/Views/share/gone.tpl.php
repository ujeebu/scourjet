<?php
/**
 * A public page that does not show (a share link revoked, expired or unknown; too many views from one client; an example
 * not published): its heading, one sentence, the way home.
 *
 * Available: $pv {title, text}.
 */
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<article class="pub-doc pub-gone">
  <h1 class="pub-h"><?= $h($pv['title'] ?? '') ?></h1>
  <p><?= $h($pv['text'] ?? '') ?></p>
  <p><a class="btn ghost sm" href="<?= $h(\App\Lib\I18n\Lang::path('/')) ?>"><?= th('Go to ScourJet') ?></a></p>
</article>
