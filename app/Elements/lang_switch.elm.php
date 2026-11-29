<?php
/**
 * The language switch of a public page's footer: each language named in itself, linking to this page in it; the page's
 * own language is marked and is not a link. A quiet group of text links, no flag, no menu.
 *
 * Params: $path (the page's English address, e.g. '/why-scourjet'; '' shows nothing), $paths (optional: [lang => address]
 * for a page whose versions have addresses of their own, a blog post's; a language it leaves out keeps Lang::path).
 */
use App\Lib\I18n\Lang;

$path = (string) ($path ?? '');
if ($path === '') { return; }
$here = Lang::current() === Lang::PSEUDO ? Lang::SOURCE : Lang::current();
$h = static fn(string $v): string => htmlspecialchars($v, ENT_COMPAT, 'UTF-8');
$paths = is_array($paths ?? null) ? $paths : [];
$href = static fn(string $l): string => is_string($paths[$l] ?? null) && str_starts_with($paths[$l], '/') ? $paths[$l] : Lang::path($path, $l);
?>
<nav class="lang-switch" aria-label="<?= ta('Language') ?>"><?php foreach (Lang::LOCALES as $l):
  if ($l === $here): ?><span lang="<?= $l ?>" aria-current="true"><?= $h(Lang::NAMES[$l]) ?></span><?php
  else: ?><a href="<?= $h($href($l)) ?>" hreflang="<?= $l ?>" lang="<?= $l ?>"><?= $h(Lang::NAMES[$l]) ?></a><?php
  endif; endforeach ?></nav>
