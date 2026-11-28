<?php
/**
 * The public pages' shell (a share link's page, the examples' gallery and pages): the brand, one page body, a quiet footer
 * with "Report this page". Light or dark as the visitor's system is (public.css). No app nav, no form, no session data, and
 * one script, public-table.js (filter, sort, show more), plus lang-pick.js on a page in every language (the header's
 * language control), neither of which calls the server: nothing on the page can reach the session of a person who is
 * signed in. Without scripts, every row shows.
 *
 * Reads $pv (the controller's): title (the heading, for the tab), robots ('noindex, nofollow' or ''), description,
 * canonical (an absolute address or ''), jsonLd (a JSON-LD document as an array, or ''), report (a mailto: link or ''),
 * lang (the page's English address when it exists in every language, Lang: hreflang links while it is indexed; hosted,
 * the language control in the header and the language switch in the footer). The page's language is the address's
 * (LocaleRoutes).
 */
use App\Lib\I18n\Lang;

$vv = (isset($this->viewVars) && is_array($this->viewVars)) ? $this->viewVars : [];
$pv = (array) ($vv['pv'] ?? []);
$h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$hosted = \App\Lib\Account\Edition::isHosted();
$ver = static fn(string $f): string => (string) (@filemtime(dirname(__DIR__) . '/Static/' . $f) ?: '1');
$links = $hosted ? (array) \App\Lib\Account\Edition::get('links', []) : [];
$langPath = (string) ($pv['lang'] ?? '');
?><!DOCTYPE html>
<html lang="<?= $h(Lang::tag()) ?>" class="pub"<?= $hosted ? ' data-edition="hosted"' : '' ?>>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $h((string) ($this->viewTitle ?? '') ?: 'ScourJet') ?></title>
  <?php if (($pv['robots'] ?? '') !== ''): ?><meta name="robots" content="<?= $h($pv['robots']) ?>"><?php endif ?>
  <?php if (($pv['description'] ?? '') !== ''): ?><meta name="description" content="<?= $h($pv['description']) ?>"><?php endif ?>
  <?php if (($pv['canonical'] ?? '') !== ''): ?><link rel="canonical" href="<?= $h($pv['canonical']) ?>"><?php endif ?>
  <?= $this->element('lang_alternates', ['path' => $langPath, 'index' => ($pv['robots'] ?? '') === ''], null, true) ?>
  <meta name="color-scheme" content="light dark">
  <link rel="icon" type="image/svg+xml" href="/favicon.svg">
  <link rel="stylesheet" href="/css/sj.css?v=<?= $ver('css/sj.css') ?>">
  <?php if ($hosted): foreach (\App\Lib\Edition\Extensions::pages()->look()['stylesheets'] as $css): ?><link rel="stylesheet" href="<?= $h($css) ?>"><?php endforeach; endif ?>
  <link rel="stylesheet" href="/css/public.css?v=<?= $ver('css/public.css') ?>">
  <noscript><style>.pt-table tr[hidden] { display: table-row; } .pt-more, .pt-filter { display: none; }</style></noscript>
  <script src="/js/public-table.js?v=<?= $ver('js/public-table.js') ?>" defer></script>
  <?php if ($hosted && $langPath !== ''): ?><script src="/js/lang-pick.js?v=<?= $ver('js/lang-pick.js') ?>" defer></script><?php endif ?>
  <?php if (is_array($pv['jsonLd'] ?? null) && $pv['jsonLd'] !== []): ?>
  <script type="application/ld+json"><?= json_encode($pv['jsonLd'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
  <?php endif ?>
</head>
<body class="pub-body">
<a class="skip" href="#main-content"><?= th('Skip to content') ?></a>
<header class="pub-top">
  <?= $this->element('brand', ['lockup' => $hosted ? 'img' : 'text', 'beta' => $hosted, 'home' => Lang::path('/')], null, true) ?>
  <?= $hosted ? $this->element('lang_pick', ['path' => $langPath], null, true) : '' ?>
</header>
<main class="pub-main" id="main-content" tabindex="-1">
  <?= $this->viewContent ?? '' ?>
</main>
<footer class="pub-foot">
  <span><?= $hosted ? th('ScourJet is made by {ujeebu}.', ['ujeebu' => '<a href="https://ujeebu.com" target="_blank" rel="noopener">Ujeebu</a>']) : th('Made with ScourJet.') ?></span>
  <?php if ($hosted): ?><a href="<?= $h(Lang::path('/why-scourjet')) ?>"><?= th('Why ScourJet') ?></a><?php endif ?>
  <?php if (!empty($links['ujeebu_terms'])): ?><a href="<?= $h($links['ujeebu_terms']) ?>" target="_blank" rel="noopener"><?= th('Terms') ?></a><?php endif ?>
  <?php if (!empty($links['ujeebu_privacy'])): ?><a href="<?= $h($links['ujeebu_privacy']) ?>" target="_blank" rel="noopener"><?= th('Privacy') ?></a><?php endif ?>
  <?php if (\App\Lib\Account\Edition::supportEmail() !== ''): ?><a href="<?= $h(Lang::path('/help')) ?>"><?= th('Help') ?></a><?php endif ?>
  <?php if (($pv['report'] ?? '') !== ''): ?><a href="<?= $h($pv['report']) ?>"><?= th('Report this page') ?></a><?php endif ?>
  <?= $hosted ? $this->element('lang_switch', ['path' => $langPath], null, true) : '' ?>
</footer>
</body>
</html>
