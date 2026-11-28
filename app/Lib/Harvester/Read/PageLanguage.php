<?php
namespace App\Lib\Harvester\Read;

/**
 * The language a page is in, and its own versions in other languages, as the page and its address
 * say them (never guessed from its words):
 * - ofAddress(): a language its address names, as the first segment of its path ("/es/blog/...",
 *   "/pt-br/", "/es_ES/"): two lower-case letters that ICU knows as a language, with or without a
 *   region;
 * - ofHtml(): the language its HTML declares (`<html lang>`, else `<meta http-equiv=content-language>`);
 * - alternates(): its own versions the HTML declares (`<link rel="alternate" hreflang="..." href="...">`);
 * - withoutAddressLanguage(): the same address without its language segment, which is a version
 *   of the page only when that address answers in a language of its own (UjeebuPageReader confirms
 *   it by the page's own `lang`).
 * Languages are primary subtags, lower case ("es" for "es-ES").
 */
final class PageLanguage
{
    /** @var array<string, true>|null the primary language subtags ICU has locales for */
    private static ?array $known = null;

    /** A language tag's primary subtag, lower case ("pt-BR", "pt_br": "pt"); '' for none. */
    public static function primary(string $tag): string
    {
        $p = strtolower(trim((string) preg_split('/[-_]/', trim($tag))[0]));
        return preg_match('/^[a-z]{2,3}$/', $p) === 1 ? $p : '';
    }

    /**
     * A search's languages (sources.languages, else its request's language), as primary subtags;
     * [] when the search names none.
     *
     * @param array<string, mixed> $sources
     * @return list<string>
     */
    public static function ofSearch(array $sources): array
    {
        $langs = (array) ($sources['languages'] ?? []);
        if ($langs === [] && is_scalar($sources['request_language'] ?? null)) { $langs = [(string) $sources['request_language']]; }
        return array_values(array_unique(array_filter(array_map(static fn($l): string => is_scalar($l) ? self::primary((string) $l) : '', $langs))));
    }

    /** The language the address's first path segment names ("/es/blog/" is "es"); null when it names none. */
    public static function ofAddress(string $url): ?string
    {
        $seg = self::firstSegment($url);
        if ($seg === null || preg_match('/^([a-z]{2})(?:[-_][a-zA-Z]{2})?$/', $seg, $m) !== 1) {
            return null;
        }
        return self::known($m[1]) ? $m[1] : null;
    }

    /** The same address without its language segment ("/es/blog/x/" is "/blog/x/"); null when it names no language. */
    public static function withoutAddressLanguage(string $url): ?string
    {
        if (self::ofAddress($url) === null) {
            return null;
        }
        $p = parse_url($url);
        $path = (string) ($p['path'] ?? '');
        $rest = (string) preg_replace('#^/[^/]+#', '', $path);
        return ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '')
            . ($rest === '' ? '/' : $rest) . (isset($p['query']) ? '?' . $p['query'] : '');
    }

    /** The language the page's HTML declares: `<html lang>`, else a content-language meta; null when it declares none. */
    public static function ofHtml(string $html): ?string
    {
        $head = substr($html, 0, 200000);
        if (preg_match('/<html\b[^>]*?\blang\s*=\s*["\']?([A-Za-z]{2,3}(?:[-_][A-Za-z0-9]+)*)/i', $head, $m) === 1) {
            $l = self::primary($m[1]);
            if ($l !== '') { return $l; }
        }
        foreach (self::tags($head, 'meta') as $a) {
            if (strtolower($a['http-equiv'] ?? '') === 'content-language' && ($l = self::primary(explode(',', $a['content'] ?? '')[0])) !== '') {
                return $l;
            }
        }
        return null;
    }

    /**
     * The page's own versions its HTML declares: `<link rel="alternate" hreflang="xx" href="...">`,
     * each as [language tag as written, lower case; absolute address]. "x-default" is no language.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function alternates(string $html, string $url): array
    {
        $out = [];
        foreach (self::tags(substr($html, 0, 200000), 'link') as $a) {
            $rel = preg_split('/\s+/', strtolower(trim($a['rel'] ?? ''))) ?: [];
            $lang = strtolower(trim($a['hreflang'] ?? ''));
            $href = trim(html_entity_decode($a['href'] ?? '', ENT_QUOTES | ENT_HTML5));
            if (!in_array('alternate', $rel, true) || $lang === '' || $lang === 'x-default' || $href === '' || self::primary($lang) === '') {
                continue;
            }
            $abs = self::absolute($href, $url);
            if ($abs !== null) { $out[$abs . "\0" . $lang] = [$lang, $abs]; }
        }
        return array_values($out);
    }

    /**
     * The version among $alternates in the first of $languages that has one: a tag of exactly that
     * language first ("en"), else one of its regions ("en-us"); never the page itself.
     *
     * @param list<array{0: string, 1: string}> $alternates
     * @param list<string> $languages primary subtags, in the search's order
     * @return array{0: string, 1: string}|null [language, address]
     */
    public static function pick(array $alternates, array $languages, string $url): ?array
    {
        $self = rtrim(strtolower($url), '/');
        foreach ($languages as $lang) {
            $best = null;
            foreach ($alternates as [$tag, $href]) {
                if (self::primary($tag) !== $lang || rtrim(strtolower($href), '/') === $self) { continue; }
                if ($tag === $lang) { return [$lang, $href]; }
                $best ??= [$lang, $href];
            }
            if ($best !== null) { return $best; }
        }
        return null;
    }

    private static function known(string $lang): bool
    {
        if (self::$known === null) {
            self::$known = [];
            if (class_exists(\ResourceBundle::class)) {
                foreach ((array) \ResourceBundle::getLocales('') as $l) {
                    $p = strtolower((string) \Locale::getPrimaryLanguage((string) $l));
                    if (strlen($p) === 2) { self::$known[$p] = true; }
                }
            }
        }
        return isset(self::$known[$lang]);
    }

    private static function firstSegment(string $url): ?string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $segs = array_values(array_filter(explode('/', $path), static fn(string $s): bool => $s !== ''));
        return $segs[0] ?? null;
    }

    /** @return list<array<string, string>> the attributes of each tag of that name, keys lower case */
    private static function tags(string $html, string $name): array
    {
        $out = [];
        if (preg_match_all('/<' . $name . '\b([^>]*)>/i', $html, $m) === false) { return []; }
        foreach ($m[1] as $attrs) {
            $a = [];
            if (preg_match_all('/([a-zA-Z:-]+)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/', $attrs, $mm, PREG_SET_ORDER) > 0) {
                foreach ($mm as $x) { $a[strtolower($x[1])] = $x[3] !== '' ? $x[3] : (($x[4] ?? '') !== '' ? $x[4] : ($x[5] ?? '')); }
            }
            $out[] = $a;
        }
        return $out;
    }

    private static function absolute(string $href, string $base): ?string
    {
        if (preg_match('#^https?://#i', $href) === 1) { return $href; }
        $b = parse_url($base);
        if (!isset($b['host'])) { return null; }
        $origin = ($b['scheme'] ?? 'https') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($href, '//')) { return ($b['scheme'] ?? 'https') . ':' . $href; }
        if (str_starts_with($href, '/')) { return $origin . $href; }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($b['path'] ?? '/')) ?: '/';
        return $origin . $dir . $href;
    }
}
