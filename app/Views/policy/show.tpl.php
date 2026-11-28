<?php
/**
 * The usage policy (spec 4.10), from app/Config/usage-policy.json (UsagePolicy): the same text the
 * content check reads. Both editions; hosted and signed out it sits in the sign-in pages' shell. In French or Spanish
 * (/fr/policy, /es/policy) each part is translated from the file's English (the catalogs, so the file and its version stay
 * the content check's), and a line says the English text prevails, with its link.
 */
use App\Lib\I18n\Lang;

$p = \App\Lib\Harvester\Policy\UsagePolicy::get();
$h = fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="view policy" data-screen="policy">
  <article class="card prose policy-text" aria-labelledby="policy-title">
    <h1 id="policy-title"><?= $h(t($p['title'])) ?></h1>
    <?php if (!Lang::isSource()): ?>
    <p class="hint"><?= th('This is a translation. The <policy>English text</policy> is the one that applies.', ['policy' => '<a href="/policy" hreflang="en">']) ?></p>
    <?php endif ?>
    <p><?= $h(t($p['intro'])) ?></p>
    <ol>
      <?php foreach ($p['categories'] as $c): ?>
        <li id="policy-<?= $h($c['key']) ?>"><b><?= $h(t($c['name'])) ?>.</b> <?= $h(t($c['text'])) ?></li>
      <?php endforeach ?>
    </ol>
    <p><?= $h(t($p['research'])) ?></p>
    <p><?= $h(t($p['process'])) ?></p>
    <p><?= $h(t($p['responsibility'])) ?></p>
  </article>
</div>
