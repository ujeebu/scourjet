<?php
namespace App\Lib\Harvester\Entity;

/**
 * Country and city names written in any language, as one form: the words of a place compared with another's (an address's
 * against an address's: EntityKeys' locality) hold each country by the first of its names (Countries, app/Config/
 * countries.json: "Deutschland" is "germany", "Reino Unido" "united kingdom") and each listed city by its first name
 * (CityNames, app/Config/city_names.json: "Lisboa" is "lisbon", "München" "munich"). One roaster read from Maps in English
 * ("Winsstraße 47, 10405 Berlin, Germany") and in German ("..., Deutschland") is then one address. A name in the countries'
 * `ambiguous` list, or right after a `not_after` word ("New Mexico"), is left as written; a city not listed is never guessed.
 *
 * The words a place writes for "number" ("nº", "Nr.": match_vocabulary.json number_marks) say nothing of where it is and
 * are left out ("Av. da República nº 6" is "Av. da República 6").
 *
 * Data only: the names are the vocabularies', folded as IdentityTokens folds text; nothing is named in code.
 */
final class PlaceNames
{
    private static ?self $standard = null;

    /**
     * @param array<string, list<string>> $forms a name's folded words, joined by a space => the words of its one form
     * @param array<string, true> $firsts the first word of every name (a run is looked up only from one)
     * @param array<string, true> $notAfter words after which a country's name is another place's
     * @param array<string, true> $countries the names that are countries' (only those wait on $notAfter)
     * @param array<string, true> $formWords every word of a one form: a place's name, never a street's
     * @param array<string, true> $numberMarks the words a place writes for "number"
     * @param array<string, true> $cities the names that are listed cities'
     */
    private function __construct(
        private readonly array $forms,
        private readonly array $firsts,
        private readonly array $notAfter,
        private readonly array $countries,
        private readonly array $formWords,
        private readonly array $numberMarks,
        private readonly int $longest,
        private readonly array $cities = [],
    ) {}

    /** The names as shipped (Countries::standard, CityNames::standard, match_vocabulary.json), read once. */
    public static function standard(): self
    {
        if (self::$standard === null) {
            $vocab = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/match_vocabulary.json'), true);
            self::$standard = self::of(Countries::standard()->nameForms(), CityNames::standard()->nameForms(), Countries::standard()->notAfterWords(),
                array_map('strval', (array) ($vocab['number_marks'] ?? [])));
        }
        return self::$standard;
    }

    /**
     * @param array<string, string> $countries a country's name => its first name
     * @param array<string, string> $cities a city's name => its first name
     * @param list<string> $notAfter
     * @param list<string> $numberMarks
     */
    public static function of(array $countries, array $cities, array $notAfter = [], array $numberMarks = []): self
    {
        $forms = [];
        $firsts = [];
        $formWords = [];
        $isCountry = [];
        $isCity = [];
        $longest = 1;
        $add = static function (string $name, string $form) use (&$forms, &$firsts, &$formWords, &$longest): ?string {
            $words = IdentityTokens::sequence($name);
            $to = IdentityTokens::sequence($form);
            if ($words === [] || $to === []) { return null; }
            $key = implode(' ', $words);
            $forms[$key] ??= $to;
            $firsts[$words[0]] = true;
            foreach ($to as $w) { $formWords[$w] = true; }
            $longest = max($longest, count($words));
            return $key;
        };
        // Cities first: a city's name that is also a country's ("Luxembourg") is one form either way.
        foreach ($cities as $name => $form) {
            $key = $add((string) $name, (string) $form);
            if ($key !== null) { $isCity[$key] = true; }
        }
        foreach ($countries as $name => $form) {
            $key = $add((string) $name, (string) $form);
            if ($key !== null) { $isCountry[$key] = true; }
        }
        $marks = [];
        foreach ($numberMarks as $m) { foreach (IdentityTokens::sequence($m) as $w) { $marks[$w] = true; } }
        $after = [];
        foreach ($notAfter as $w) { foreach (IdentityTokens::sequence($w) as $t) { $after[$t] = true; } }
        return new self($forms, $firsts, $after, $isCountry, $formWords, $marks, $longest, $isCity);
    }

    /**
     * $tokens (IdentityTokens::sequence of a place) with each country's and listed city's name as its one form, and the
     * words for "number" left out; the other words as they are, in their order.
     *
     * @param list<string> $tokens
     * @return list<string>
     */
    public function canonical(array $tokens): array
    {
        $out = [];
        foreach ($this->scan($tokens) as [$t, $key]) {
            if ($key === null) { $out[] = $t; } else { array_push($out, ...$this->forms[$key]); }
        }
        return $out;
    }

    /**
     * The listed cities and the countries $tokens name (a place's folded words, in any language or in their one forms), each
     * by its one form: ['cities' => ["copenhagen"], 'countries' => ["denmark"]]. A name that is both (Luxembourg) is in both.
     *
     * @param list<string> $tokens
     * @return array{cities: list<string>, countries: list<string>}
     */
    public function named(array $tokens): array
    {
        $out = ['cities' => [], 'countries' => []];
        foreach ($this->scan($tokens) as [, $key]) {
            if ($key === null) { continue; }
            $form = implode(' ', $this->forms[$key]);
            if (isset($this->cities[$key])) { $out['cities'][$form] = true; }
            if (isset($this->countries[$key])) { $out['countries'][$form] = true; }
        }
        return ['cities' => array_map('strval', array_keys($out['cities'])), 'countries' => array_map('strval', array_keys($out['countries']))];
    }

    /**
     * $tokens without the countries' and listed cities' names they write, in any language ("Kadeau Copenhagen" is "Kadeau",
     * "Yoga Studio Barcelona" "Yoga Studio"), and without the words for "number"; the other words in their order.
     *
     * @param list<string> $tokens
     * @return list<string>
     */
    public function withoutNames(array $tokens): array
    {
        $out = [];
        foreach ($this->scan($tokens) as [$t, $key]) {
            if ($key === null) { $out[] = $t; }
        }
        return $out;
    }

    /**
     * $tokens read left to right: each a [word, null], or a country's or listed city's name as [its words joined, its key in
     * $forms]; the words for "number" left out.
     *
     * @param list<string> $tokens
     * @return list<array{0: string, 1: ?string}>
     */
    private function scan(array $tokens): array
    {
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (isset($this->numberMarks[$t])) { continue; }
            if (isset($this->firsts[$t])) {
                for ($len = min($this->longest, $n - $i); $len >= 1; $len--) {
                    $key = implode(' ', array_slice($tokens, $i, $len));
                    if (!isset($this->forms[$key])) { continue; }
                    // "New Mexico" is a state, "Nova Scotia" a province: a country's name right after such a word is left as it is.
                    if (isset($this->countries[$key]) && $i > 0 && isset($this->notAfter[$tokens[$i - 1]])) { continue; }
                    $out[] = [$key, $key];
                    $i += $len - 1;
                    continue 2;
                }
            }
            $out[] = [$t, null];
        }
        return $out;
    }

    /** Whether a folded word is a word of a country's or a listed city's one form ("berlin", "germany", "kingdom"): a place's name, no street's. */
    public function isNameWord(string $token): bool
    {
        return isset($this->formWords[$token]);
    }
}
