<?php
/**
 * Self-hosted: the focused shell for setup, sign-in and the privacy page. The brand, one column, a footer with the privacy
 * page. No app nav: these pages come before the app (or, for the privacy page, beside it). English only. Styles: sj.css
 * plus local.css; scripts: htmx and sj.js (the forms' busy state and the CSRF header), setup.js on the setup pages.
 * The page's values travel unescaped in $vv (the views escape what they print).
 */
$vv = (isset($this->viewVars) && is_array($this->viewVars)) ? (array) ($this->viewVars['vv'] ?? []) : [];
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$csrf = \App\Lib\Local\LocalSession::csrf();
$v = static fn(string $f): string => (string) (@filemtime(dirname(__DIR__) . '/Static/' . $f) ?: '1');
?><!DOCTYPE html>
<html lang="en" data-edition="local">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h((string) ($this->viewTitle ?? '') ?: 'ScourJet') ?></title>
  <?php if ($csrf !== ''): ?><meta name="csrf-token" content="<?= $h($csrf) ?>"><?php endif ?>
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
  <link rel="preload" href="/fonts/manrope-latin.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="/css/sj.css?v=<?= $v('css/sj.css') ?>">
  <link rel="stylesheet" href="/css/local.css?v=<?= $v('css/local.css') ?>">
  <script src="/js/htmx.min.js" defer></script>
  <script src="/js/sj.js?v=<?= $v('js/sj.js') ?>" defer></script>
  <?php if (!empty($vv['setupJs'])): ?><script src="/js/setup.js?v=<?= $v('js/setup.js') ?>" defer></script><?php endif ?>
</head>
<body class="lauth">
<a class="skip" href="#main-content">Skip to content</a>
<header class="lauth-top">
  <?= $this->element('brand', ['lockup' => 'text', 'beta' => false, 'home' => '/'], null, true) ?>
</header>
<main class="lauth-main" id="main-content" tabindex="-1">
  <?= $this->viewContent ?? '' ?>
</main>
<footer class="lauth-foot">
  <span>ScourJet 1.0 beta, self-hosted</span>
  <?php if (empty($vv['onPrivacy'])): ?><a href="/privacy">What leaves this machine</a><?php endif ?>
</footer>
<div id="sj-toast" class="toast" role="status" hidden></div>
<div id="sj-live" class="sr-only" role="status" aria-live="polite" aria-atomic="true"></div>
</body>
</html>
