<?php

namespace App\Lib\I18n;

use Symfony\Component\Yaml\Yaml;
use Taphra\L10n;

/**
 * What a language's catalog (app/Translations/<lang>.yml) lacks or gets wrong, against the English the pages use
 * (Strings): strings not translated yet (missing: the page shows them in English), translations of English no page uses
 * any more (stale: the English changed or went), and translations that break a rule: not the same placeholders or tag
 * pairs as the English, a plural branch the language does not have or no "other" branch, a message intl cannot read, an
 * em or en dash, an exclamation mark, a spaced hyphen; in French a colon, semicolon or question mark with no space
 * before it; in Spanish a question with no opening ¿. bin/l10n-check.php prints it; the catalog tests fail on any of it.
 */
final class CatalogCheck
{
    /** The languages with a catalog (every language but the source). */
    public const LANGS = ['fr', 'es'];

    /** @var array<string, array{source: string, context: ?string, where: list<string>}> */
    private array $sources;

    public function __construct(private readonly string $root)
    {
        $this->sources = Strings::all($root);
    }

    /** @return array<string, array{source: string, context: ?string, where: list<string>}> */
    public function sources(): array
    {
        return $this->sources;
    }

    /** The catalog of $lang as stored: catalog key => translation. @return array<string, string> */
    public function catalog(string $lang): array
    {
        $file = $this->root . '/app/Translations/' . $lang . '.yml';
        $raw = is_file($file) ? Yaml::parseFile($file) : [];
        return is_array($raw) ? L10n::flatten($raw) : [];
    }

    /** English texts the catalog has no translation for. @return list<string> catalog keys */
    public function missing(string $lang): array
    {
        return array_values(array_diff(array_keys($this->sources), array_keys($this->catalog($lang))));
    }

    /** Translations of English that no page uses any more. @return list<string> catalog keys */
    public function stale(string $lang): array
    {
        return array_values(array_diff(array_keys($this->catalog($lang)), array_keys($this->sources)));
    }

    /**
     * The translations that break a rule, each with why. @return list<string> "key: why"
     */
    public function problems(string $lang): array
    {
        $out = [];
        $categories = L10n::pluralCategories($lang);
        foreach ($this->catalog($lang) as $key => $text) {
            $source = $this->sources[$key]['source'] ?? null;
            foreach (self::textProblems($text, $lang) as $why) { $out[] = $key . ': ' . $why; }
            if ($source === null) { continue; }
            if (L10n::placeholders($source) !== L10n::placeholders($text)) {
                $out[] = $key . ': placeholders ' . json_encode(L10n::placeholders($text)) . ', the English has ' . json_encode(L10n::placeholders($source));
            }
            if (Text::tags($source) !== Text::tags($text)) {
                $out[] = $key . ': tags ' . json_encode(Text::tags($text)) . ', the English has ' . json_encode(Text::tags($source));
            }
            foreach (L10n::pluralBranches($text) as $arg => $branches) {
                $odd = array_values(array_filter($branches, static fn(string $b): bool => !str_starts_with($b, '=') && !in_array($b, $categories, true)));
                if ($odd !== []) { $out[] = $key . ': plural ' . $arg . ' has ' . implode(', ', $odd) . ', which ' . $lang . ' does not use'; }
                if (!in_array('other', $branches, true)) { $out[] = $key . ': plural ' . $arg . ' has no "other" branch'; }
            }
            if (class_exists(\MessageFormatter::class) && str_contains($text, '{') && \MessageFormatter::create($lang, $text) === null) {
                $out[] = $key . ': not a message intl can read';
            }
        }
        return $out;
    }

    /**
     * The copy rules a text breaks, in any language: an em or en dash, an exclamation mark, a spaced hyphen as a dash;
     * French: : ; ? with no space before them; Spanish: a ? with no ¿. @return list<string>
     */
    public static function textProblems(string $text, string $lang): array
    {
        $out = [];
        $plain = (string) preg_replace('/<[^>]+>|\{[^{}]*\}/', ' ', $text);   // tags and plain placeholders are not copy
        if (preg_match('/[\x{2013}\x{2014}]|&[mn]dash;|&#821[12];/u', $text)) { $out[] = 'an em or en dash'; }
        if (preg_match('/[!¡]/u', $text)) { $out[] = 'an exclamation mark'; }
        if (preg_match('/\p{L}[.,;:)]? - \p{L}/u', $plain)) { $out[] = 'a spaced hyphen standing in for a dash'; }
        if ($lang === 'fr') {
            $bare = (string) preg_replace('#https?://\S+|\d:\d#', ' ', $plain);
            if (preg_match('/[^\s\x{00A0}\x{202F}][:;?]/u', $bare)) { $out[] = 'no space before a colon, semicolon or question mark'; }
            if (preg_match('/«(?![\s\x{00A0}])|(?<![\s\x{00A0}])»/u', $bare)) { $out[] = 'no space inside « »'; }
            if (str_contains($text, "'")) { $out[] = 'a straight apostrophe (French uses ’)'; }
        }
        if ($lang === 'es' && str_contains($plain, '?') && !str_contains($plain, '¿')) { $out[] = 'a question with no opening ¿'; }
        return $out;
    }

    /** Everything a language's catalog lacks or gets wrong, as lines; empty when it is complete. @return list<string> */
    public function report(string $lang): array
    {
        return [
            ...array_map(static fn(string $k): string => 'missing: ' . $k, $this->missing($lang)),
            ...array_map(static fn(string $k): string => 'stale: ' . $k, $this->stale($lang)),
            ...array_map(static fn(string $p): string => 'problem: ' . $p, $this->problems($lang)),
        ];
    }
}
