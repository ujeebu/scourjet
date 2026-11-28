<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Language\TextUnits;

/**
 * A search result screened against the request before it is read: a result whose title and
 * snippet share no word of the request's subject (its content words, past the words that only
 * say how to collect: app/Config/request_words.json, and past numbers) is off the request and
 * not read (an encyclopedia's page for a year, an unrelated report). A word is matched on its
 * first STEM letters, so word forms and close languages meet ("dentists", "dentaire"). A result
 * whose title and snippet give fewer than MIN_WORDS words (a brand's name alone) is read: nothing
 * says it is off.
 *
 * A search in several languages screens each result on the subject's words in each of them: the
 * request's own words, and the subject and entity terms the drafter states per language
 * (sources.terms: [{language, subject, entity}]). Words of a script with spaces and suffixes
 * (Latin, Cyrillic, Greek) meet on their first STEM letters; words of a script whose words take
 * prefixes or are written with no spaces (Arabic, Hebrew, Han, kana, Thai...) meet when one holds
 * the other (أسنان in الأسنان). When in doubt, a result is read, never dropped:
 * - its script is written by none of the words the screen has (a Japanese result for a request
 *   with no Japanese word);
 * - its script is written with no spaces and no word breaker is installed (intl);
 * - the search has a language of the result's script whose terms the drafter did not state.
 * A search wholly in English, as every search before the terms existed, is screened as before on
 * the request's own words (its terms are not used).
 */
final class ResultScreen
{
    /** Letters a word is matched on. */
    private const STEM = 4;
    /** Fewest words a result's title and snippet must give for it to be judged off (fewer: read). */
    private const MIN_WORDS = 4;
    /** Shortest word of the request kept. */
    private const MIN_LETTERS = 3;

    /** @var array<string, true> stems of the words of scripts with spaces */
    private array $stems = [];
    /** @var array<string, list<string>> by script family: whole words of scripts with prefixes or no spaces */
    private array $words = [];
    /** @var array<string, true> the script families the screen's words write */
    private array $scripts = [];
    /** @var array<string, true> script families of a search language whose terms are not stated (their results are read) */
    private array $unstated = [];

    /**
     * @param list<array{language?: string, subject?: list<string>, entity?: list<string>}> $terms the drafter's terms per language
     * @param list<string> $languages the search's languages (sources.languages), the request's first
     */
    public function __construct(string $objective, array $terms = [], array $languages = [], string $requestLanguage = '')
    {
        $skip = self::requestWords();
        foreach (IdentityTokens::sequence($objective) as $w) {
            if (mb_strlen($w) < self::MIN_LETTERS || preg_match('/\d/', $w) === 1 || isset($skip[$w])) { continue; }
            $this->add($w);
        }
        $languages = array_values(array_unique(array_map(static fn($l): string => strtolower(substr(trim((string) $l), 0, 2)), $languages)));
        $request = strtolower(substr(trim($requestLanguage), 0, 2));
        // A search wholly in English is screened as before: on the request's own words.
        if (array_diff($languages, ['en']) === [] && in_array($request, ['', 'en'], true)) { return; }
        $stated = [];
        foreach ($terms as $t) {
            if (!is_array($t)) { continue; }
            $lang = strtolower(substr(trim((string) ($t['language'] ?? '')), 0, 2));
            $n = 0;
            foreach ([...(array) ($t['subject'] ?? []), ...(array) ($t['entity'] ?? [])] as $phrase) {
                foreach (TextUnits::words(is_scalar($phrase) ? (string) $phrase : '') as $w) {
                    if (!TextUnits::isEvidence($w) || preg_match('/\d/', $w) === 1 || isset($skip[$w])) { continue; }
                    $this->add($w);
                    $n++;
                }
            }
            if ($lang !== '' && $n > 0) { $stated[$lang] = true; }
        }
        foreach ($languages as $l) {
            if ($l === '' || $l === $request || isset($stated[$l])) { continue; }
            foreach (self::familiesOf($l) as $f) { $this->unstated[$f] = true; }
        }
    }

    /** True when the screen can say anything (the request has subject words). */
    public function active(): bool
    {
        return $this->stems !== [] || $this->words !== [];
    }

    /** True when the result's title and snippet name none of the request's subject words. @param array<string,mixed> $result */
    public function off(array $result): bool
    {
        if (!$this->active()) { return false; }
        // A url written as the title or in the snippet says nothing of what the page is about.
        $text = trim((string) preg_replace('#\b(https?://|www\.)\S+#i', ' ', (string) ($result['title'] ?? '') . ' ' . (string) ($result['description'] ?? $result['snippet'] ?? '')));
        $family = self::family(TextUnits::script($text));
        // When in doubt, read: a script the screen has no word of, one it cannot cut into words, a language of the search with no terms.
        if ($family !== '' && (!isset($this->scripts[$family]) || isset($this->unstated[$family])
            || (TextUnits::hasNoSpaceScript($text) && !TextUnits::icu()))) {
            return false;
        }
        $words = 0;
        foreach (IdentityTokens::sequence($text) as $w) {
            if (preg_match('/\d/', $w) === 1) { continue; }
            $f = self::family(TextUnits::script($w));
            // A word of a script the screen holds whole words of meets them by holding; any other as before, by its stem.
            $whole = !self::stems($f) && isset($this->words[$f]);
            if ($whole ? !TextUnits::isEvidence($w) : mb_strlen($w) < self::MIN_LETTERS) { continue; }
            if ($whole ? $this->holds($f, $w) : isset($this->stems[self::stem($w)])) { return false; }
            $words++;
        }
        // Too few words to say what it is about (a brand's name, "Directory"): ambiguous, so it is read.
        return $words >= self::MIN_WORDS;
    }

    private function add(string $w): void
    {
        $f = self::family(TextUnits::script($w));
        if ($f === '') { return; }
        $this->scripts[$f] = true;
        if (self::stems($f)) { $this->stems[self::stem($w)] = true; }
        else { $this->words[$f][] = $w; }
    }

    /** A word of the result holds one of the screen's words of its script, or is held by one. */
    private function holds(string $family, string $w): bool
    {
        foreach ($this->words[$family] ?? [] as $s) {
            if (str_contains($w, $s) || (TextUnits::isEvidence($w) && str_contains($s, $w))) { return true; }
        }
        return false;
    }

    /** Scripts whose words meet on their first letters (spaces between words, endings for forms). */
    private static function stems(string $family): bool
    {
        return in_array($family, ['Latin', 'Cyrillic', 'Greek', 'Armenian', 'Georgian'], true);
    }

    /** A script's family: Han and kana are one (Japanese mixes them). */
    private static function family(string $script): string
    {
        return in_array($script, ['Han', 'Hiragana', 'Katakana'], true) ? 'Han' : $script;
    }

    /** @return list<string> the script families a language is written in (app/Config/language_scripts.json; Latin when it names none) */
    private static function familiesOf(string $language): array
    {
        static $byLanguage = null;
        if ($byLanguage === null) {
            $j = (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/language_scripts.json'), true);
            $byLanguage = [];
            foreach ((array) ($j['scripts'] ?? []) as $script => $code) { $byLanguage[(string) $code][] = self::family((string) $script); }
            if (is_string($j['han'] ?? null)) { $byLanguage[$j['han']][] = 'Han'; }
            $byLanguage['ja'][] = 'Han';
            $byLanguage['ko'][] = 'Han';
        }
        return array_values(array_unique($byLanguage[$language] ?? ['Latin']));
    }

    private static function stem(string $w): string
    {
        return mb_substr($w, 0, self::STEM);
    }

    /** @var array<string, true>|null */
    private static ?array $requestWordSet = null;

    /** @return array<string, true> */
    private static function requestWords(): array
    {
        if (self::$requestWordSet === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/request_words.json'), true);
            self::$requestWordSet = [];
            foreach ((array) ($j['words'] ?? []) as $w) { self::$requestWordSet[IdentityTokens::fold((string) $w)] = true; }
        }
        return self::$requestWordSet;
    }
}
