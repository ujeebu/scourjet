<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Knowledge\SearchRecipe;

/**
 * A site search on a parameter that names one specific entity (a company's board name, an
 * account, an id: Knowledge\SearchParamKinds) is run only with a name the request itself states:
 * never with a word of what the request is about. "Remote PHP jobs that require a master's degree"
 * names no company, so a job board's search with company=php (boards.example/php, a board that
 * does not exist) is never called; "PHP jobs at Northwind Labs" names one, and the board's search
 * with company=northwindlabs is.
 *
 * A value is named by the request when it is, letters and digits only and ignoring case, a run of
 * one to four of the request's words ("northwindlabs" for "Northwind Labs"). It is a word of the
 * subject when it is such a run of the words that say what one row is and what it is about
 * (sources.entity_type, its list noun and other nouns, and each language's subject and entity
 * terms): "php" for a
 * search whose one row is a "remote PHP job".
 */
final class SiteSearchEntities
{
    /** Longest run of the request's words a name is matched against. */
    private const MAX_WORDS = 4;

    /**
     * The words that say what one row is and what it is about, from a search's sources.
     *
     * @param array<string, mixed> $sources
     * @return list<string>
     */
    public static function topicWords(array $sources): array
    {
        $out = [];
        $add = static function ($v) use (&$out): void {
            if (is_string($v) && trim($v) !== '') { $out[] = trim($v); }
        };
        $add($sources['entity_type'] ?? null);
        $add($sources['entity_plural'] ?? null);
        foreach ([...(array) ($sources['entity_terms'] ?? []), ...(array) ($sources['entity_synonyms'] ?? [])] as $t) { $add($t); }
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            if (!is_array($t)) { continue; }
            foreach ([...(array) ($t['subject'] ?? []), ...(array) ($t['entity'] ?? [])] as $w) { $add($w); }
        }
        return array_values(array_unique($out));
    }

    /**
     * The entity parameters of a site search whose value the request does not name, or names only
     * as a word of its subject: [param => value]. Empty when the search may run as written.
     *
     * @param array<string, mixed> $search the site search's values by parameter name
     * @param list<string> $topicWords
     * @return array<string, string>
     */
    public static function unnamed(SearchRecipe $recipe, array $search, string $request, array $topicWords): array
    {
        $out = [];
        foreach ($recipe->entityParams() as $name) {
            $v = $search[$name] ?? null;
            if (!is_scalar($v) || is_bool($v) || trim((string) $v) === '') { continue; }
            if (!self::names((string) $v, $request) || self::names((string) $v, implode(' . ', $topicWords))) {
                $out[$name] = (string) $v;
            }
        }
        return $out;
    }

    /** Why such a site search is searched on the web instead, in words. @param array<string, string> $unnamed */
    public static function why(string $site, array $unnamed): string
    {
        $parts = [];
        foreach ($unnamed as $k => $v) { $parts[] = "{$k}={$v}"; }
        return "site search {$site}: " . implode(', ', $parts) . ' names one specific '
            . (count($unnamed) === 1 ? (string) array_key_first($unnamed) : 'entity')
            . ' the request does not name (a word of what it is about is no such name): searched on the web instead';
    }

    /** True when $value is a run of one to MAX_WORDS of $text's words (letters and digits only, any case). */
    public static function names(string $value, string $text): bool
    {
        $key = self::key($value);
        if ($key === '') { return false; }
        // Words of the text; a punctuation mark between two words ends a run (". " joins separate phrases).
        $phrases = preg_split('/[.,;:!?()\[\]"“”«»]+/u', mb_strtolower($text)) ?: [];
        foreach ($phrases as $phrase) {
            $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}\'’&+-]+/u', $phrase) ?: [], static fn(string $w): bool => self::key($w) !== ''));
            $n = count($words);
            for ($i = 0; $i < $n; $i++) {
                $run = '';
                for ($j = $i; $j < min($n, $i + self::MAX_WORDS); $j++) {
                    $run .= self::key($words[$j]);
                    if ($run === $key) { return true; }
                    if (strlen($run) >= strlen($key)) { break; }
                }
            }
        }
        return false;
    }

    /** Letters and digits only, lower case. */
    private static function key(string $s): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($s));
    }
}
