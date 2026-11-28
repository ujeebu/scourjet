<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Harvester\Language\Vocabulary;

/**
 * A value that is only a count of other entities ("9+ stores", "Available from 2 retailers", "12
 * offres", "8店舗"): an aggregator's summary of how many sellers list an item, never a seller's or an
 * entry's name, so a text column that names one (an organisation, the row's identity) never keeps it
 * (RowNormalizer). A column that holds a count (a number column, or one named with a count word,
 * app/Config/count_words.json) keeps it. The nouns are data (app/Config/entity_counts.json, every
 * language: a page may be in any).
 */
final class EntityCount
{
    /** The most words written before the count ("available from", "compare prices from"). */
    private const MAX_LEAD_WORDS = 3;

    /** True when the value is only a number (with "+" or "more") and a plural noun of other entities, or "1" and its singular. */
    public static function is(string $value): bool
    {
        $v = mb_strtolower(trim(\App\Lib\Harvester\Language\LocaleNumbers::ascii($value)));
        if ($v === '' || preg_match('/\d/', $v) !== 1 || mb_strlen($v) > 60) { return false; }
        $alt = static fn(string $category): string => implode('|', array_map(static fn(string $w): string => preg_quote(mb_strtolower($w), '/'), Vocabulary::words('entity_counts', $category)));
        $plural = $alt('count_nouns');
        if ($plural === '') { return false; }
        $one = $alt('one');
        $lead = '(?:[\p{L}\']+\s+){0,' . self::MAX_LEAD_WORDS . '}';
        $more = '(?:(?:more|plus|mehr|mas|más|de plus)\s+)?';
        // "9+ stores", "available from 2 retailers", "8店舗" (no space before a noun of a script without spaces), "1 store".
        return preg_match('/^' . $lead . '\d[\d.,]*\s*\+?\s*' . $more . '(?:' . $plural . ')\.?$/u', $v) === 1
            || ($one !== '' && preg_match('/^' . $lead . '(?<![\d.,])1\s*\+?\s*(?:' . $one . ')\.?$/u', $v) === 1);
    }

    /** True when a text column may hold a count (its name says it counts: count_words.json), so a count is its value. */
    public static function countColumn(string $column): bool
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($column), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = array_flip(array_map('mb_strtolower', Vocabulary::words('count_words', 'count')));
        foreach ($words as $w) { if (isset($count[$w]) && $w !== 'of') { return true; } }
        return false;
    }
}
