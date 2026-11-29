<?php

namespace App\Lib\I18n;

use Taphra\L10n;

/**
 * The language a page is shown in (the public pages: the landing page, Why ScourJet, the examples, the blog, the usage
 * policy, the waitlist, sign-up and sign-in). English is the source and keeps the current addresses; French and Spanish live under
 * /fr/ and /es/ (LocaleRoutes reads the prefix). The signed-in app stays English for now. The language comes from the
 * address only: no cookie, no redirect by Accept-Language on an indexed page.
 *
 * Text is English source text as the key (Text, catalogs in app/Translations/<lang>.yml, Taphra's L10n).
 */
final class Lang
{
    /** The source language: its text is in the code, it has no catalog and keeps the unprefixed addresses. */
    public const SOURCE = 'en';

    /** The public pages' languages, in the language switch's order. */
    public const LOCALES = ['en', 'fr', 'es'];

    /** Each language named in itself, as the switch shows it. */
    public const NAMES = ['en' => 'English', 'fr' => 'Français', 'es' => 'Español'];

    /** Open Graph's og:locale of each language. */
    public const OG = ['en' => 'en_US', 'fr' => 'fr_FR', 'es' => 'es_ES'];

    /**
     * The pseudo-locale (tests and screenshots only, never an address): English text accented, about a third longer and
     * bracketed (Pseudo), so a string that does not go through the catalogs shows plainly, and so does a box too tight for
     * longer languages.
     */
    public const PSEUDO = 'en-XA';

    /** The pages (GET) that exist in every language. */
    private const PAGES = ['/', '/about', '/why-scourjet', '/examples', '/policy', '/help', '/waitlist', '/signup', '/signin', '/blog', '/blog/feed.xml'];

    /** The forms those pages send (POST), answered in the page's language. */
    private const FORMS = ['/waitlist', '/signup'];

    private static string $current = self::SOURCE;

    private static bool $pseudo = false;

    /** The language of this request's page: 'en', 'fr', 'es' (or the pseudo-locale in tests). */
    public static function current(): string
    {
        return self::$current;
    }

    /** True when the page is in the source language (English). */
    public static function isSource(): bool
    {
        return self::$current === self::SOURCE;
    }

    /** Sets the page's language (an unknown one reads as English). The pseudo-locale replaces English while pseudo() is on. */
    public static function set(string $locale): void
    {
        $locale = in_array($locale, self::LOCALES, true) ? $locale : self::SOURCE;
        self::$current = $locale === self::SOURCE && self::$pseudo ? self::PSEUDO : $locale;
        L10n::setLocale($locale);
    }

    /** Tests: show the English pages in the pseudo-locale (on), or in English again (off). */
    public static function pseudo(bool $on): void
    {
        self::$pseudo = $on;
        self::set(self::$current === self::PSEUDO ? self::SOURCE : self::$current);
    }

    /** The page's language for <html lang> and hreflang. */
    public static function tag(): string
    {
        return self::$current;
    }

    /** The page's og:locale. */
    public static function ogLocale(): string
    {
        return self::OG[self::$current] ?? self::OG[self::SOURCE];
    }

    /** The languages other than the page's, as og:locale:alternate values. @return list<string> */
    public static function ogAlternates(): array
    {
        $out = [];
        foreach (self::LOCALES as $l) {
            if ($l !== self::current()) { $out[] = self::OG[$l]; }
        }
        return $out;
    }

    /** True when $path (no prefix, no query) is a page or a form that every language has. */
    public static function localized(string $path, string $method = 'GET'): bool
    {
        $path = self::norm($path);
        if (in_array(strtoupper($method), ['GET', 'HEAD'], true)) {
            return in_array($path, self::PAGES, true) || preg_match('#^/(?:examples|blog)/[a-z0-9]+(?:-[a-z0-9]+)*$#', $path) === 1;
        }
        return strtoupper($method) === 'POST' && in_array($path, self::FORMS, true);
    }

    /**
     * The address of $href in $locale (default: the page's): unchanged in English and for a page that has no other
     * language (the app, Sign in with Ujeebu); else under /<lang>, the home page as /<lang>/. Keeps the query and the
     * fragment.
     */
    public static function path(string $href, ?string $locale = null): string
    {
        $locale ??= self::$current === self::PSEUDO ? self::SOURCE : self::$current;
        if ($locale === self::SOURCE || !in_array($locale, self::LOCALES, true) || !str_starts_with($href, '/') || str_starts_with($href, '//')) {
            return $href;
        }
        $cut = strcspn($href, '?#');
        $path = substr($href, 0, $cut);
        if (!self::localized($path)) {
            return $href;
        }
        $path = self::norm($path);
        return '/' . $locale . ($path === '/' ? '/' : $path) . substr($href, $cut);
    }

    /**
     * Reads a language prefix: '/fr/why-scourjet' is ['fr', '/why-scourjet'], '/fr' and '/fr/' are ['fr', '/'], an
     * address with no language prefix is ['en', the address]. @return array{0: string, 1: string}
     */
    public static function split(string $path): array
    {
        $path = self::norm($path);
        foreach (self::LOCALES as $l) {
            if ($l === self::SOURCE) { continue; }
            if ($path === '/' . $l) { return [$l, '/']; }
            if (str_starts_with($path, '/' . $l . '/')) { return [$l, self::norm(substr($path, strlen($l) + 1))]; }
        }
        return [self::SOURCE, $path];
    }

    /**
     * The page at $path in every language, absolute, for hreflang: en, fr, es and x-default (English). Empty when the
     * site's address is not known ($base ''): hreflang needs whole addresses. @return array<string, string>
     */
    public static function alternates(string $path, string $base): array
    {
        if (preg_match('#^https?://#', $base) !== 1) { return []; }
        $base = rtrim($base, '/');
        $out = [];
        foreach (self::LOCALES as $l) { $out[$l] = $base . self::path($path, $l); }
        $out['x-default'] = $out[self::SOURCE];
        return $out;
    }

    /** The page's own address in its language, absolute ('' when the site's address is not known). */
    public static function canonical(string $path, string $base): string
    {
        return preg_match('#^https?://#', $base) === 1 ? rtrim($base, '/') . self::path($path) : '';
    }

    private static function norm(string $path): string
    {
        return '/' . trim($path, '/');
    }
}
