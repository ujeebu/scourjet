<?php
/**
 * A public page's versions in every language, for search engines: <link rel="alternate" hreflang> for en, fr, es and
 * x-default (English), whole addresses. Nothing when the site's address is not known (PublicPages::base) or the page is
 * not indexed.
 *
 * Params: $path (the page's English address, e.g. '/why-scourjet'; '' for none), $index (bool, default true), $hreflang
 * (optional: [lang => absolute address], the versions of a page whose addresses are its own, a blog post's: only those).
 */
$path = (string) ($path ?? '');
$alternates = $path !== '' && ($index ?? true)
    ? (is_array($hreflang ?? null) ? $hreflang : \App\Lib\I18n\Lang::alternates($path, \App\Lib\Share\PublicPages::base())) : [];
foreach ($alternates as $lang => $href): ?>
  <link rel="alternate" hreflang="<?= htmlspecialchars($lang, ENT_COMPAT, 'UTF-8') ?>" href="<?= htmlspecialchars($href, ENT_COMPAT, 'UTF-8') ?>">
<?php endforeach;
