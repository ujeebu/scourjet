<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Language\LanguageGuess;

/**
 * The plan's queries taking turns by language (the parked change queries_by_language): a search
 * in several languages (sources.languages: the request's own, and the place's) runs a query of
 * each of them from its first round, instead of all of the planner's queries in the first
 * language before any in the next. Within a language the planner's order is kept.
 *
 * A query's language: the one its own params set (`lang`), else the one its script or marks tell
 * (LanguageGuess::ofQuery), else the one whose words of the search's terms (sources.terms: each
 * language's subject and entity words) it holds, counting only words no other language's terms
 * hold; a query none of these places is in the language of the query before it (a planner writes
 * a language's queries together), the first ones in the request's language. Nothing here names a
 * language or a kind of row: the terms are the synthesizer's, per search.
 */
final class LanguageTurns
{
    /**
     * The queries reordered so each language takes a turn in its first-round order (the request's
     * language first, then sources.languages' order); a search in one language, or one whose
     * queries are all in one, is returned as it is.
     *
     * @param list<DiscoveryInput> $queries
     * @return list<DiscoveryInput>
     */
    public static function order(JobConfig $config, array $queries): array
    {
        $langs = self::languages($config);
        if (count($langs) < 2 || count($queries) < 2) { return $queries; }
        $buckets = [];
        $prev = $langs[0];
        foreach ($queries as $q) {
            $lang = self::languageOf($config, $q) ?? $prev;
            $prev = $lang;
            $buckets[$lang][] = $q;
        }
        if (count($buckets) < 2) { return $queries; }
        // The request's language first, then the search's other languages in their order, then any other a query set itself.
        $order = array_values(array_unique(array_merge(array_values(array_intersect($langs, array_keys($buckets))), array_keys($buckets))));
        $out = [];
        for ($i = 0; count($out) < count($queries); $i++) {
            foreach ($order as $lang) {
                if (isset($buckets[$lang][$i])) { $out[] = $buckets[$lang][$i]; }
            }
        }
        return $out;
    }

    /** The language a query is in (a primary code), or null when nothing tells it. */
    public static function languageOf(JobConfig $config, DiscoveryInput $q): ?string
    {
        if (is_string($q->params['lang'] ?? null) && trim($q->params['lang']) !== '') {
            return LanguageGuess::primary($q->params['lang']);
        }
        if ($q->kind !== 'query' || preg_match('#^https?://#i', $q->value)) { return null; }
        $langs = self::languages($config);
        $guess = LanguageGuess::ofQuery($q->value, $langs);
        // A guess from the one Latin-written language of the search only (the marks did not tell) is no evidence when the
        // search has several Latin-written languages; ofQuery answers null then, so a guess here is the script's or the marks'.
        if ($guess !== null) { return LanguageGuess::primary($guess); }
        return self::byTerms($config, $q->value);
    }

    /**
     * The search's languages as primary codes, the request's first. @return list<string>
     */
    public static function languages(JobConfig $config): array
    {
        $src = $config->sources();
        $all = array_map(static fn($l): string => is_scalar($l) ? LanguageGuess::primary((string) $l) : '', (array) ($src['languages'] ?? []));
        $req = is_scalar($src['request_language'] ?? null) ? LanguageGuess::primary((string) $src['request_language']) : '';
        return array_values(array_unique(array_filter(array_merge($req !== '' ? [$req] : [], $all), 'strlen')));
    }

    /** The language whose own words of the search's terms the query holds most (words two languages share do not count). */
    private static function byTerms(JobConfig $config, string $query): ?string
    {
        $words = [];
        foreach ((array) ($config->sources()['terms'] ?? []) as $t) {
            if (!is_array($t) || !is_scalar($t['language'] ?? null)) { continue; }
            $lang = LanguageGuess::primary((string) $t['language']);
            foreach (array_merge((array) ($t['subject'] ?? []), (array) ($t['entity'] ?? [])) as $phrase) {
                foreach (self::words(is_scalar($phrase) ? (string) $phrase : '') as $w) { $words[$w][$lang] = true; }
            }
        }
        $score = [];
        foreach (array_unique(self::words($query)) as $w) {
            if (count($words[$w] ?? []) === 1) {
                $lang = (string) array_key_first($words[$w]);
                $score[$lang] = ($score[$lang] ?? 0) + 1;
            }
        }
        if ($score === []) { return null; }
        arsort($score);
        $top = array_slice($score, 0, 2, true);
        return count($top) === 2 && reset($top) === end($top) ? null : (string) array_key_first($top);
    }

    /** @return list<string> the lower-cased words of a text (letters only) */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}+/u', mb_strtolower($text, 'UTF-8'), $m);
        return array_values(array_filter($m[0], static fn(string $w): bool => mb_strlen($w) > 1));
    }
}
