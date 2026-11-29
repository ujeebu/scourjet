<?php
/**
 * The language control in a public page's header: a small button, a globe and the page's language in short (EN, FR, ES),
 * that opens a short list of the languages, each named in itself and linking to this page in it (the same addresses as
 * the footer's lang_switch); the page's own language is marked (aria-current). A native <details>, so it opens and
 * closes without scripts; lang-pick.js closes it on Escape (focus back on the button), on a click beside it and when
 * focus leaves it. Not a landmark: the footer's switch is the "Language" navigation.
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
<details class="lang-pick" data-lang-pick>
  <summary class="lang-pick-btn"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="8" r="6.25"/><path d="M1.75 8h12.5"/><path d="M8 1.75c1.65 1.75 2.5 3.85 2.5 6.25S9.65 12.5 8 14.25C6.35 12.5 5.5 10.4 5.5 8S6.35 3.5 8 1.75Z"/></svg><span class="sr-only"><?= th('Language') ?> </span><span class="lang-pick-code"><?= $h(strtoupper($here)) ?></span></summary>
  <ul class="lang-pick-menu"><?php foreach (Lang::LOCALES as $l): ?>
    <li><a href="<?= $h($href($l)) ?>" hreflang="<?= $l ?>" lang="<?= $l ?>"<?= $l === $here ? ' aria-current="true"' : '' ?>><?= $h(Lang::NAMES[$l]) ?><?php if ($l === $here): ?><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3.5 8.5l3 3 6-7"/></svg><?php endif ?></a></li><?php endforeach ?>
  </ul>
</details>
