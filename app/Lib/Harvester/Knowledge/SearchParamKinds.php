<?php
namespace App\Lib\Harvester\Knowledge;

/**
 * What kind of value a site search parameter takes, from the site guide's own description of it
 * (app/Config/site_search_params.json): an entity parameter names one specific thing the site
 * lists pages under, such as a company's board name, an account, a ticker or an id. It is written
 * in a set format (a pattern the guide gives, or a number) and its name, description or format
 * hint says it is a name or an identifier, and nothing in them says it is a place, a language or
 * search words.
 *
 * A job board's `company` ("Board name: the part after boards.example/", with a pattern and the
 * hint "must be the board name from the company's URL") is one; a `tag` ("Job tag: role or
 * skill"), a `query` of search words, a city slug or a country code are not.
 */
final class SearchParamKinds
{
    /** @var array{place: list<string>, language: list<string>, topic: list<string>, naming: list<string>}|null */
    private static ?array $words = null;

    /**
     * True when the parameter names one specific entity.
     *
     * @param array<string, mixed> $param one parameter as SearchRecipe keeps it (name, type, pattern, pattern_hint, description)
     */
    public static function isEntity(array $param): bool
    {
        $formatted = (is_string($param['pattern'] ?? null) && $param['pattern'] !== '')
            || (is_string($param['pattern_hint'] ?? null) && trim($param['pattern_hint']) !== '')
            || in_array(strtolower((string) ($param['type'] ?? '')), ['int', 'integer'], true);
        if (!$formatted || ($param['enum'] ?? null) !== null) { return false; }
        $text = self::text($param);
        $w = self::words();
        foreach (['place', 'language', 'topic'] as $kind) {
            if (self::mentions($text, $w[$kind])) { return false; }
        }
        return self::mentions($text, $w['naming']);
    }

    /** The parameter's name (its parts as words), description and format hint, lower case, one space between words. */
    private static function text(array $param): string
    {
        $parts = [
            str_replace(['_', '-'], ' ', (string) ($param['name'] ?? '')),
            (string) ($param['description'] ?? ''),
            (string) ($param['pattern_hint'] ?? ''),
        ];
        $t = mb_strtolower(implode(' . ', $parts));
        return ' ' . trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $t)) . ' ';
    }

    /** @param list<string> $words words or phrases, matched whole */
    private static function mentions(string $text, array $words): bool
    {
        foreach ($words as $w) {
            $w = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($w)));
            if ($w !== '' && str_contains($text, ' ' . $w . ' ')) { return true; }
        }
        return false;
    }

    /** @return array{place: list<string>, language: list<string>, topic: list<string>, naming: list<string>} */
    private static function words(): array
    {
        if (self::$words === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/site_search_params.json'), true);
            $list = static fn(string $k): array => array_values(array_filter(array_map('strval', (array) ($j[$k] ?? [])), 'strlen'));
            self::$words = ['place' => $list('place'), 'language' => $list('language'), 'topic' => $list('topic'), 'naming' => $list('naming')];
        }
        return self::$words;
    }
}
