<?php
namespace App\Lib\Harvester\Understanding;

use App\Lib\Harvester\Entity\{Countries, IdentityTokens};

/**
 * Whether one of the reading's assumptions may be asked before the search spends anything: its impact, by rule. Before any web
 * search, name lookup or credit, a new search asks the person the reading's open choices, its highest stakes first, at most
 * three (the operator, 2026-11-29: "We need a couple of questions to get the ask right before spending one second looking for
 * stuff"; Understander::assumptions). An assumption is of high impact, and so may be asked, when its kind's policy lets it be
 * asked (app/Config/request_assumptions.json `asks`: what counts, the scope, what one row is, what a named thing is, the time
 * window and which details matter are asked when open; the place only when the request names none or a vague area; where to
 * look, the languages and a column's value never) and it is a real choice:
 *
 * - a question with two options or more;
 * - not a question about method (which source to trust, where to look) or about rows missing a value or closed;
 * - not a question about what shows or proves that a row meets the request's words ("what proves a bakery is artisanal"),
 *   unless it is about a name the request writes ("what counts as proof that a company uses Figma");
 * - for the place, the request names no country, region or people's name (Entity\Countries) and none of the words its
 *   options use (the reading's kind aside), unless it names only a vague area ("the Nantes area");
 * - no question about a price's basis (one-time or recurring): a request that names a recurring price settles it, and the
 *   price rule settles it for one that does not (Validators\PriceBasis).
 *
 * Which of them are asked, and in which order, is the reading's stakes (Understander::assumptions); what the request states is
 * never asked (Assumptions::stated). Words are data (the config's `words`), folded as names are; nothing here names a use case
 * or a language. The same request with the same assumptions always gets the same impact.
 */
final class Impact
{
    /** Share of two questions' words in common for them to ask the same point. */
    private const SAME_SHARE = 0.6;

    /** @var array<string, array<string, true>>|null the config's word lists, folded */
    private static ?array $words = null;

    /** @return array<string, true> one of the config's word lists, folded */
    private static function list(string $name): array
    {
        if (self::$words === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/request_assumptions.json'), true);
            self::$words = [];
            foreach ((array) ($j['words'] ?? []) as $k => $list) {
                if (!is_array($list)) { continue; }
                foreach ($list as $w) {
                    $f = IdentityTokens::fold((string) $w);
                    if ($f !== '') { self::$words[$k][$f] = true; }
                }
            }
        }
        return self::$words[$name] ?? [];
    }

    /** The phrases of a config word list, folded, longest first. @return list<string> */
    public static function phrases(string $name): array
    {
        $p = array_keys(self::list($name));
        usort($p, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        return $p;
    }

    /**
     * The impact of assumption $x on the rows of $request ('high': it may be asked; 'low': planned with as the best guess,
     * shown on the plan card) and why it is low ('' when high).
     *
     * @param array<string, mixed> $x an assumption as Assumptions::clean keeps it
     * @param array<string, true> $kind the reading's kind words (kindWords())
     * @return array{0: 'high'|'low', 1: string}
     */
    public static function of(array $x, string $request, array $kind = []): array
    {
        $policy = Assumptions::policy((string) ($x['about'] ?? ''));
        $question = trim((string) ($x['question'] ?? ''));
        $options = Assumptions::options($x);
        if ($policy === 'never') { return ['low', 'its kind is never asked: planned with as the best guess']; }
        if ($question === '') { return ['low', 'no question settles it']; }
        if (count($options) < Assignment::MIN_OPTIONS) { return ['low', 'nothing to choose between']; }
        if (self::aboutMethod($question)) { return ['low', 'a question about method: where to look or which source to trust is the search\'s to decide']; }
        if (self::aboutFill($question)) { return ['low', 'a question about rows missing a value or closed: the plan keeps them as the request says']; }
        if (self::aboutProof($question, $request)) {
            return ['low', 'a question about what shows a row meets the request\'s words: read from its pages, with their plain meaning'];
        }
        if ($policy === 'unnamed' && !self::vaguePlace($request) && self::placeNamed($request, $options, $kind)) {
            return ['low', 'the request names its place'];
        }
        if (Understander::asksPriceBasis(['text' => $question, 'options' => $options], $request)) {
            return ['low', 'a price\'s basis: the request or the price rule settles it'];
        }
        return ['high', ''];
    }

    /**
     * True when a question is one the search never asks whatever it is about: about method (where to look, which source to
     * trust) or about rows missing a value, or closed or inactive ones. The reading's own question is held to it too.
     */
    public static function pesters(string $question): bool
    {
        return self::aboutMethod($question) || self::aboutFill($question);
    }

    /** True when two questions ask the same point: most of the words of the shorter one are the other's. */
    public static function sameQuestion(string $a, string $b): bool
    {
        $x = array_unique(array_map(self::stem(...), self::content($a)));
        $y = array_unique(array_map(self::stem(...), self::content($b)));
        $n = min(count($x), count($y));
        if ($n < 2) { return false; }
        return count(array_intersect($x, $y)) / $n >= self::SAME_SHARE;
    }

    /** The reading's kind words, folded and stemmed (stem(): its kind, plural and other nouns). @return array<string, true> */
    public static function kindWords(Assignment $a): array
    {
        $out = [];
        foreach ([$a->kind, $a->kindPlural, ...$a->kindSynonyms] as $t) {
            foreach (self::content((string) $t) as $w) { $out[self::stem($w)] = true; }
        }
        return $out;
    }

    /** True when the question asks where to look or which source to trust. */
    public static function aboutMethod(string $question): bool
    {
        return self::says($question, 'method');
    }

    /**
     * True when the question asks about rows missing a value, or closed or inactive ones, in any wording of the config's
     * `fill` ("closed", "currently open", "no longer operating", "en activité", "تعمل حاليا").
     */
    public static function aboutFill(string $question): bool
    {
        return self::says($question, 'fill');
    }

    /**
     * True when the question asks what shows or proves that a row meets the request's words ("Which headcount evidence is
     * acceptable?", "Qu'est-ce qui prouve qu'une boulangerie est artisanale ?"), and names none of the names the request
     * writes (names()): what a use of a named product counts as is asked ("What counts as proof that a company uses Figma?").
     */
    public static function aboutProof(string $question, string $request): bool
    {
        if (!self::says($question, 'proof')) { return false; }
        return array_intersect_key(array_flip(self::words($question)), self::names($request)) === [];
    }

    /** True when the request names only a vague area ("the Nantes area", "near Lyon", "la région nantaise"). */
    public static function vaguePlace(string $request): bool
    {
        return self::says($request, 'vague_places');
    }

    /**
     * True when the request names the place a place assumption is about: a country, a region or its people's name
     * (Entity\Countries), or a word its options use that the request uses too (the reading's kind words aside: "Valencia
     * ciudad", "Europe", "big cities").
     *
     * @param list<string> $options
     * @param array<string, true> $kind
     */
    public static function placeNamed(string $request, array $options, array $kind = []): bool
    {
        if (Countries::standard()->placesIn($request)['named'] !== []) { return true; }
        $req = array_values(array_filter(self::content($request), static fn(string $w): bool => !self::ofKind($w, $kind)));
        foreach ($options as $o) {
            foreach (self::content((string) $o) as $w) {
                if (self::ofKind($w, $kind)) { continue; }
                foreach ($req as $r) { if (self::same($w, $r)) { return true; } }
            }
        }
        return false;
    }

    /**
     * One form a folded word and its other forms share, to compare words: a Latin word of four letters or more without a
     * plural's ending, then an -ing's or -ed's, then a final vowel of gender ("hours": hour; "cities": city; "artisanales" and
     * "artisanal": artisanal; "veganas" and "vegano": vegan; "reviewing" and "reviews": review). Any other word, a number and a
     * word with a digit are kept as written.
     */
    public static function stem(string $w): string
    {
        if (mb_strlen($w) <= 3 || preg_match('/^\p{Latin}+$/u', $w) !== 1) { return $w; }
        if (str_ends_with($w, 'ies') && mb_strlen($w) > 4) { return mb_substr($w, 0, -3) . 'y'; }
        if (str_ends_with($w, 's') && !str_ends_with($w, 'ss')) { $w = mb_substr($w, 0, -1); }
        if (mb_strlen($w) >= 6 && str_ends_with($w, 'ing')) { $w = mb_substr($w, 0, -3); }
        elseif (mb_strlen($w) >= 6 && str_ends_with($w, 'ed')) { $w = mb_substr($w, 0, -2); }
        if (mb_strlen($w) >= 4 && preg_match('/[aeo]$/u', $w) === 1) { $w = mb_substr($w, 0, -1); }
        return $w;
    }

    /**
     * The names the request writes, folded: a word written with a capital inside a sentence ("Figma", "Holded"), in capitals
     * ("ESN"), with a digit among letters ("S25"), or in Latin letters within words of another script. @return array<string, true>
     */
    private static function names(string $request): array
    {
        $function = self::list('function');
        $out = [];
        $other = preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $request) === 1;
        $start = true;
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'’-]*|[.!?]/u', $request, $m);
        foreach ($m[0] as $t) {
            if (preg_match('/^[.!?]$/u', $t) === 1) { $start = true; continue; }
            // A name's possessive ending and an elided article before it are no part of it ("Exa's", "d'Airtable").
            $t = (string) preg_replace(['/[\'’]s$/u', '/^(?:[cdjlmnst]|qu)[\'’](?=\p{Lu})/u'], '', $t);
            $name = preg_match('/\p{L}/u', $t) === 1 && preg_match('/\p{N}/u', $t) === 1
                || preg_match('/^\p{Lu}{2,}$/u', $t) === 1
                || (!$start && preg_match('/^\p{Lu}/u', $t) === 1)
                || ($other && preg_match('/^\p{Latin}/u', $t) === 1);
            $start = false;
            if (!$name) { continue; }
            foreach (self::words($t) as $w) { if (!isset($function[$w])) { $out[$w] = true; } }
        }
        return $out;
    }

    /** True when the folded $text holds a phrase of the config's list $name, as whole words. */
    private static function says(string $text, string $name): bool
    {
        $t = ' ' . implode(' ', self::words($text)) . ' ';
        foreach (array_keys(self::list($name)) as $p) {
            if (str_contains($t, ' ' . $p . ' ')) { return true; }
        }
        return false;
    }

    /** @return list<string> the folded words of $text */
    private static function words(string $text): array
    {
        $f = IdentityTokens::fold($text);
        return $f === '' ? [] : array_values(array_filter(explode(' ', $f), 'strlen'));
    }

    /** @return list<string> the folded words of $text but its function words */
    private static function content(string $text): array
    {
        $f = self::list('function');
        return array_values(array_filter(self::words($text), static fn(string $w): bool => !isset($f[$w])));
    }

    /** True when a word is one of the reading's kind words, by its stem. @param array<string, true> $kind */
    private static function ofKind(string $w, array $kind): bool
    {
        return $kind !== [] && isset($kind[self::stem($w)]);
    }

    /** True when two folded words are one word by their stems ("cities" and "city", "ciudades" and "ciudad"). */
    private static function same(string $a, string $b): bool
    {
        return $a === $b || self::stem($a) === self::stem($b);
    }
}
