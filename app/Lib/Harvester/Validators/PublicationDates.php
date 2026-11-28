<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Harvester\Language\TextUnits;

/**
 * The date columns that hold an entity's publication or posting date (an article's, a paper's, a
 * job post's, a listing's): a date column named with a publication word ("published_at",
 * "date_de_publication", "公開日"), or, when the schema names none, a date column named only as a
 * date ("date") in a request that writes a publication word ("articles published in the last 30
 * days"). The words are data, in several languages (app/Config/publication_words.json).
 *
 * When the entity is the page it is read on (its own page, read for that one entity), the page's
 * own publication date is such a column's value (Validators\RangeEvidence::shown, $pageDate).
 */
final class PublicationDates
{
    /**
     * @param array<string, string> $types field => type
     * @return list<string>
     */
    public static function columns(array $types, string $objective): array
    {
        $named = [];
        $plain = [];
        foreach ($types as $field => $type) {
            if (strtolower((string) $type) !== 'date') { continue; }
            $field = (string) $field;
            if (self::writes($field, self::vocabulary()['words'])) { $named[] = $field; continue; }
            $words = self::tokens($field);
            if ($words !== [] && array_diff($words, self::vocabulary()['date_words']) === []) { $plain[] = $field; }
        }
        if ($named !== []) { return $named; }
        return $plain !== [] && self::writes($objective, self::vocabulary()['words']) ? $plain : [];
    }

    /** True when the text writes one of the words (a word of a no-space script: inside the text). @param list<string> $words */
    private static function writes(string $text, array $words): bool
    {
        $tokens = self::tokens($text);
        $joined = str_replace(' ', '', TextUnits::fold($text));
        foreach ($words as $w) {
            if (TextUnits::hasNoSpaceScript($w) ? str_contains($joined, $w) : in_array($w, $tokens, true)) { return true; }
        }
        return false;
    }

    /** @return list<string> the folded words, split on what is no letter or digit (an underscore too) */
    private static function tokens(string $text): array
    {
        return array_values(array_filter(explode(' ', TextUnits::fold($text)), static fn(string $w): bool => $w !== ''));
    }

    /** @var array{words: list<string>, date_words: list<string>}|null */
    private static ?array $vocabulary = null;

    /** @return array{words: list<string>, date_words: list<string>} every language's words, folded */
    private static function vocabulary(): array
    {
        if (self::$vocabulary === null) {
            $j = (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/publication_words.json'), true);
            $flat = static fn(array $byLanguage): array => array_values(array_unique(array_filter(array_map(static fn($w): string => TextUnits::fold((string) $w),
                array_merge(...array_values(array_map(static fn($l): array => (array) $l, $byLanguage)))))));
            self::$vocabulary = ['words' => $flat((array) ($j['words'] ?? [])), 'date_words' => $flat((array) ($j['date_words'] ?? []))];
        }
        return self::$vocabulary;
    }
}
